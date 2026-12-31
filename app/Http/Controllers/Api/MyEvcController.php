<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DocumentHolder;
use App\Models\DocumentType;
use App\Models\OfficialDocument;
use App\Services\AuditLogger;
use App\Support\Reference;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Intégration My EVC.
 * My EVC transmet les dossiers d'apprenants éligibles ; la délivrance reste une décision humaine
 * (contrôle pédagogique + approbation dans le registre).
 */
class MyEvcController extends Controller
{
    /** Documents délivrés (publiés ou révoqués), page par page : alimente « Certificats délivrés » dans My EVC. */
    public function index(Request $request)
    {
        $data = $request->validate(['type' => 'nullable|string|max:40', 'par_page' => 'nullable|integer|min:1|max:200']);
        $page = OfficialDocument::with(['type', 'holder'])->whereIn('status', ['publie', 'revoque'])->whereNotNull('reference')
            ->when($data['type'] ?? null, fn ($q, $v) => $q->whereHas('type', fn ($t) => $t->where('code', $v)))
            ->orderByDesc('issued_at')->orderByDesc('id')->paginate((int) ($data['par_page'] ?? 100));

        return response()->json([
            'documents' => $page->getCollection()->map(fn ($d) => $this->present($d) + ['promotion' => $d->promotion, 'formation_intitule' => $d->formationLabel()])->values(),
            'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total(),
        ]);
    }

    public function show(string $reference)
    {
        $doc = OfficialDocument::with(['type', 'holder'])->where('reference', Reference::normalize($reference))->first();

        return $doc ? response()->json($this->present($doc)) : response()->json(['message' => 'Référence inconnue.'], 404);
    }

    /** Suivi d'un dossier transmis par My EVC (interrogé chaque minute par « registre:sync »). */
    public function dossier(Request $request, int $document)
    {
        $data = $request->validate(['matricule' => 'required|string|max:80']);
        $doc = OfficialDocument::with(['type', 'holder'])->whereKey($document)
            ->whereHas('holder', fn ($q) => $q->where('external_id', $data['matricule']))->firstOrFail();

        return response()->json($this->present($doc));
    }

    /** PDF officiel d'un document publié, remis à My EVC après contrôle d'intégrité. */
    public function pdf(Request $request, string $reference)
    {
        $data = $request->validate(['matricule' => 'required|string|max:80']);
        $doc = OfficialDocument::where('reference', Reference::normalize($reference))
            ->whereHas('holder', fn ($q) => $q->where('external_id', $data['matricule']))->firstOrFail();
        abort_unless($doc->status === 'publie' && $doc->pdf_path && $doc->pdf_sha256, 409, 'Le PDF officiel n’est pas disponible.');
        $disk = Storage::disk('local');
        abort_unless($disk->exists($doc->pdf_path), 404);
        abort_unless(hash_equals($doc->pdf_sha256, hash_file('sha256', $disk->path($doc->pdf_path))), 409, 'L’intégrité du PDF ne peut pas être confirmée.');

        return $disk->download($doc->pdf_path, $doc->reference.'.pdf', [
            'Content-Type' => 'application/pdf', 'Cache-Control' => 'no-store, private',
            'X-Document-SHA256' => $doc->pdf_sha256,
        ]);
    }

    public function holderDocuments(string $externalId)
    {
        $holder = DocumentHolder::where('external_id', $externalId)->first();
        if (! $holder) {
            return response()->json(['message' => 'Apprenant inconnu du registre.'], 404);
        }

        return response()->json([
            'apprenant' => ['matricule' => $holder->external_id, 'nom' => $holder->full_name],
            'documents' => $holder->documents()->with('type')->get()->map(fn ($d) => $this->present($d)),
        ]);
    }

    /** Crée un dossier en brouillon à partir des données My EVC (aucune référence attribuée). */
    public function storeDossier(Request $request)
    {
        $data = $request->validate([
            'matricule' => ['required', 'string', 'max:80'],
            'nom' => ['required', 'string', 'max:160'],
            'email' => ['nullable', 'email'],
            'promotion' => ['nullable', 'string', 'max:40'],
            'type' => ['required', Rule::exists('document_types', 'code')],
            'formation' => ['nullable', Rule::in(array_keys(config('evc.formations')))],
            'criteres' => ['nullable', 'array'],
            'commentaire' => ['nullable', 'string', 'max:2000'],
            'civilite' => ['nullable', 'in:M,Mme'],
            'details' => ['nullable', 'array'],
        ]);
        $type = DocumentType::where('code', $data['type'])->firstOrFail();
        if ($type->requires_formation && empty($data['formation'])) {
            return response()->json(['message' => 'Formation obligatoire pour ce type.'], 422);
        }

        $doc = DB::transaction(function () use ($data, $type) {
            $holder = DocumentHolder::firstOrCreate(['external_id' => $data['matricule']], [
                'full_name' => DocumentHolder::normalizeName($data['nom']),
                'email' => $data['email'] ?? null,
                'promotion' => $data['promotion'] ?? null,
            ]);

            $existing = OfficialDocument::where('holder_id', $holder->id)->where('document_type_id', $type->id)
                ->where('formation', $data['formation'] ?? null)->whereNotIn('status', ['rejete', 'revoque'])->first();
            if ($existing) {
                return $existing;
            }

            $doc = OfficialDocument::create([
                'document_type_id' => $type->id,
                'holder_id' => $holder->id,
                'formation' => $data['formation'] ?? null,
                'promotion' => $data['promotion'] ?? null,
                'status' => 'brouillon',
                'source' => 'my_evc',
                'internal_note' => trim(($data['commentaire'] ?? '')."\nCritères transmis par My EVC : ".json_encode($data['criteres'] ?? [], JSON_UNESCAPED_UNICODE)),
                'details' => array_filter(array_merge(
                    \Illuminate\Support\Arr::only($data['details'] ?? [], ['inscription', 'statut', 'contenu', 'format', 'fin_formation', 'poste', 'debut', 'fin', 'missions', 'mention', 'formation_intitule', 'modules']),
                    ['civilite' => $data['civilite'] ?? null]
                )) ?: null,
            ]);
            AuditLogger::log('creation', 'Dossier transmis par My EVC', $doc);

            return $doc;
        });

        return response()->json($this->present($doc), $doc->wasRecentlyCreated ? 201 : 200);
    }

    private function present(OfficialDocument $d): array
    {
        return [
            'id' => $d->id,
            'reference' => $d->reference,
            'type' => $d->type->code,
            'formation' => $d->formation,
            'titulaire' => $d->holder->full_name,
            'matricule' => $d->holder->external_id,
            'statut' => $d->status,
            'delivre_le' => $d->issued_at?->toDateString(),
            'mention' => $d->detail('mention'),
            'pdf_disponible' => $d->status === 'publie' && filled($d->pdf_path) && filled($d->pdf_sha256)
                && Storage::disk('local')->exists($d->pdf_path),
            'pdf_sha256' => $d->status === 'publie' ? $d->pdf_sha256 : null,
            'template_version' => $d->template_version,
            'url_verification' => $d->isPublic() ? route('public.show', $d->reference) : null,
        ];
    }
}

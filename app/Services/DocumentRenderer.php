<?php

namespace App\Services;

use App\Models\OfficialDocument;
use App\Models\User;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Génère les documents officiels (certificat, attestations, lettre) à partir
 * des gabarits resources/views/documents, en HTML (aperçu) ou en PDF (dompdf).
 */
class DocumentRenderer
{
    private const LANDSCAPE = ['certificat'];

    /** 1 / 1,28 : hauteur de ligne de Lora (ascendante 1006 + descendante 274, pour 1000 unités). */
    public const FONT_HEIGHT_RATIO = 0.78125;

    /** Paliers de resserrement (.fit1 … .fitN) si le texte d'une attestation atteint la zone de signature. */
    public const FIT_LEVELS = 3;

    private const FIT_TYPES = ['attestation_formation', 'attestation_stage'];

    /** Données transmises au gabarit. */
    public function context(OfficialDocument $doc, bool|string $specimen = false): array
    {
        $doc->loadMissing(['type', 'holder']);
        $details = array_merge($this->defaults($doc), array_filter($doc->details ?? [], fn ($v) => ! blank($v)));
        $issued = $doc->issued_at?->toDateString();

        return [
            'type' => $doc->type->code,
            'name' => $doc->holder->full_name,
            'formationLabel' => $doc->formationLabel(),
            'modules' => $doc->isCustomFormation() ? $doc->modules() : [],
            'reference' => $doc->reference,
            'issued' => $issued,
            'year' => substr($issued ?? now()->toDateString(), 0, 4),
            'details' => $details,
            'qr' => $doc->reference && $doc->public_token ? $this->qr(route('public.qr', $doc->public_token)) : null,
            'specimen' => $specimen,
            'certificate' => $doc->type->code === 'recommandation' ? $this->certificateOf($doc) : null,
        ];
    }

    /** Valeurs par défaut des champs de contenu. */
    public function defaults(OfficialDocument $doc): array
    {
        return [
            'civilite' => 'M',
            'signataire' => 'dg',
            'statut' => 'en_cours',
            'contenu' => config('evc.contenus_defaut.'.$doc->formation) ?: null,
        ];
    }

    /** Aperçu de travail tant que la référence n'est pas attribuée ; mention de révocation ensuite. */
    public function watermarkFor(OfficialDocument $doc): bool|string
    {
        if ($doc->status === 'revoque') {
            return 'DOCUMENT RÉVOQUÉ';
        }

        return $doc->reference ? false : true;
    }

    public function html(OfficialDocument $doc, bool $pdf = false, bool|string|null $specimen = null, bool $embed = false, ?int $fit = null): string
    {
        $fit ??= $pdf ? 0 : $this->fitLevel($doc, $specimen);
        $ctx = $this->context($doc, $specimen ?? $this->watermarkFor($doc));
        $asset = $pdf
            ? fn (string $f) => public_path('documents-assets/'.$f)
            : fn (string $f) => asset('documents-assets/'.$f);

        return view('documents.page', [
            'ctx' => $ctx,
            'asset' => $asset,
            'pdf' => $pdf,
            'embed' => $embed,
            'fit' => $fit,
            'landscape' => in_array($ctx['type'], self::LANDSCAPE, true),
            'title' => $doc->type->label.' — '.$ctx['name'].($ctx['reference'] ? ' — '.$ctx['reference'] : ''),
        ])->render();
    }

    public function pdf(OfficialDocument $doc, bool|string|null $specimen = null): string
    {
        $options = $this->options();

        return $this->render($doc, $specimen, $options, $this->fitLevel($doc, $specimen, $options))->output();
    }

    private function options(): Options
    {
        $options = new Options();
        $options->setChroot([public_path('documents-assets')]);
        $options->setIsRemoteEnabled(false);
        $options->setIsFontSubsettingEnabled(true);
        $options->setDefaultFont('Lora');
        $options->setDpi(150);
        // dompdf multiplie chaque interligne par (hauteur de la police / corps). Pour Lora (boîte 1,28 × 1,1 par défaut),
        // les lignes étaient ~1,4 fois plus espacées qu'à l'écran. Ce ratio ramène l'interligne PDF à celui du navigateur.
        $options->setFontHeightRatio(self::FONT_HEIGHT_RATIO);
        $options->setFontDir(storage_path('app/dompdf-fonts'));
        $options->setFontCache(storage_path('app/dompdf-fonts'));
        $options->setTempDir(storage_path('app/dompdf-tmp'));
        foreach (['app/dompdf-fonts', 'app/dompdf-tmp'] as $dir) {
            if (! is_dir(storage_path($dir))) {
                mkdir(storage_path($dir), 0775, true);
            }
        }

        return $options;
    }

    /**
     * Palier de resserrement (0 = mise en page normale) pour que le texte ne passe jamais sous la signature.
     * Mesuré sur le rendu PDF et appliqué à l'identique à l'aperçu écran (mis en cache par version du dossier).
     */
    public function fitLevel(OfficialDocument $doc, bool|string|null $specimen = null, ?Options $options = null): int
    {
        if (! in_array($doc->type->code, self::FIT_TYPES, true)) {
            return 0;
        }
        $key = 'evc-fit:'.$doc->id.':'.optional($doc->updated_at)->timestamp.':'.config('evc.template_version').':'
            .md5(json_encode([$doc->details, $doc->reference, $doc->issued_at, $specimen ?? $this->watermarkFor($doc)]));

        return Cache::remember($key, now()->addDays(30), function () use ($doc, $specimen, $options) {
            $options ??= $this->options();
            for ($fit = 0; $fit < self::FIT_LEVELS; $fit++) {
                $box = [];
                $this->render($doc, $specimen, $options, $fit, $box);
                if (! $this->overflows($box)) {
                    return $fit;
                }
            }

            return self::FIT_LEVELS;
        });
    }

    private function render(OfficialDocument $doc, bool|string|null $specimen, Options $options, int $fit, ?array &$box = null): Dompdf
    {
        $box = [];
        $dompdf = new Dompdf($options);
        $this->watchLayout($dompdf, $box);
        $dompdf->loadHtml($this->html($doc, true, $specimen, false, $fit), 'UTF-8');
        $dompdf->setPaper('A4', in_array($doc->type->code, self::LANDSCAPE, true) ? 'landscape' : 'portrait');
        $dompdf->addInfo('Title', $doc->type->label.' — '.$doc->holder->full_name);
        $dompdf->addInfo('Author', config('evc.school'));
        $dompdf->addInfo('Subject', $doc->reference ? 'Document officiel n° '.$doc->reference : 'Aperçu de travail');
        $dompdf->render();

        return $dompdf;
    }

    /**
     * Produit et fige le PDF officiel au moment de la délivrance.
     * Le fichier n'est jamais régénéré après publication.
     */
    public function generate(OfficialDocument $doc, User $user): string
    {
        if ($doc->is_legacy) {
            throw new WorkflowException('Les documents historiques ne sont pas regénérés : leur PDF d’origine fait foi.');
        }
        if (! $doc->reference) {
            throw new WorkflowException('Le PDF officiel ne peut être généré qu’après l’attribution de la référence.');
        }
        if (in_array($doc->status, ['publie', 'revoque'], true)) {
            throw new WorkflowException('Le document est publié : son PDF officiel est figé.');
        }

        $bytes = $this->pdf($doc, false);
        $hash = hash('sha256', $bytes);
        $path = 'documents/'.$doc->reference.'-'.Str::lower(Str::random(8)).'.pdf';
        Storage::disk('local')->put($path, $bytes);

        $old = $doc->generated_pdf_path;
        $doc->update([
            'generated_pdf_path' => $path,
            'generated_sha256' => $hash,
            'generated_at' => now(),
            'template_version' => config('evc.template_version'),
            'pdf_path' => $path,
            'pdf_sha256' => $hash,
            'updated_by' => $user->id,
        ]);
        AuditLogger::log('generation', ($old ? 'PDF officiel regénéré' : 'PDF officiel généré').' (empreinte '.substr($hash, 0, 16).'…)', $doc, null,
            ['fichier' => $path, 'sha256' => $hash, 'gabarit' => config('evc.template_version'), 'ancien' => $old], $user->id);

        return $path;
    }

    /**
     * Direction générale : remplace le PDF d'un document publié par une version produite avec le gabarit actuel
     * (correction de mise en page). L'ancien fichier est conservé ; ancienne et nouvelle empreinte sont tracées.
     */
    public function regeneratePublished(OfficialDocument $doc, User $user, string $motif): string
    {
        if ($doc->is_legacy) {
            throw new WorkflowException('Les documents historiques ne sont pas regénérés : leur PDF d’origine fait foi.');
        }
        if ($doc->status !== 'publie' || ! $doc->reference) {
            throw new WorkflowException('Seul un document publié peut être regénéré par cette action.');
        }

        $bytes = $this->pdf($doc, false);
        $hash = hash('sha256', $bytes);
        $path = 'documents/'.$doc->reference.'-'.Str::lower(Str::random(8)).'.pdf';
        Storage::disk('local')->put($path, $bytes);

        $old = ['fichier' => $doc->pdf_path, 'sha256' => $doc->pdf_sha256, 'gabarit' => $doc->template_version];
        $doc->update([
            'generated_pdf_path' => $path,
            'generated_sha256' => $hash,
            'generated_at' => now(),
            'template_version' => config('evc.template_version'),
            'pdf_path' => $path,
            'pdf_sha256' => $hash,
            'updated_by' => $user->id,
        ]);
        AuditLogger::log('regeneration', 'PDF publié regénéré (gabarit '.config('evc.template_version').') : '.$motif, $doc, null,
            ['motif' => $motif, 'ancien' => $old, 'nouveau' => ['fichier' => $path, 'sha256' => $hash]], $user->id);

        return $path;
    }

    /** Relève, pendant le rendu, le bas du bloc de texte (.ac) et le haut de la zone de signature (.abot). */
    private function watchLayout(Dompdf $dompdf, array &$box): void
    {
        $dompdf->setCallbacks([['event' => 'end_frame', 'f' => function ($frame) use (&$box) {
            $node = $frame->get_node();
            if (! $node instanceof \DOMElement) {
                return;
            }
            $classes = explode(' ', (string) $node->getAttribute('class'));
            $b = $frame->get_border_box();
            if (in_array('ac', $classes, true)) {
                $box['content'] = max($box['content'] ?? 0, $b['y'] + $b['h']);
            } elseif (in_array('abot', $classes, true)) {
                $box['bottom'] = $b['y'];
            }
        }]]);
    }

    /** Vrai si le texte descend dans la zone de signature (marge de 3 mm). */
    private function overflows(array $box): bool
    {
        return isset($box['content'], $box['bottom']) && $box['content'] > $box['bottom'] - 3 * 72 / 25.4;
    }

    /** Certificat publié du titulaire (cité dans la lettre de recommandation). */
    private function certificateOf(OfficialDocument $doc): ?string
    {
        return OfficialDocument::query()
            ->where('holder_id', $doc->holder_id)
            ->whereHas('type', fn ($q) => $q->where('is_certificate', true))
            ->where('status', 'publie')
            ->when($doc->formation, fn ($q) => $q->orderByRaw('formation = ? desc', [$doc->formation]))
            ->orderByDesc('issued_at')
            ->value('reference');
    }

    /** QR code en image (data URI), utilisable dans les pages d'administration. */
    public function qrDataUri(string $text, int $scale = 8): ?string
    {
        return $this->qr($text, $scale);
    }

    /** QR code en image PNG (GD) ou SVG, intégré directement dans le document. */
    private function qr(string $url, int $scale = 8): ?string
    {
        if (! class_exists(QRCode::class)) {
            return null;
        }
        $png = extension_loaded('gd');
        $options = new QROptions([
            'outputType' => $png ? QROutputInterface::GDIMAGE_PNG : QROutputInterface::MARKUP_SVG,
            'eccLevel' => EccLevel::M,
            'scale' => $scale,
            'addQuietzone' => false,
            'outputBase64' => true,
        ]);

        return (new QRCode($options))->render($url);
    }
}

<?php

namespace Tests\Feature;

use App\Models\OfficialDocument;
use App\Models\User;
use App\Services\DocumentWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Contrat attendu par My EVC (App\Services\RegistreService) : ne pas retirer ces routes ni ces champs. */
class ApiMyEvcTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['evc.api_token' => str_repeat('a', 64)]);
        Storage::fake('local');
        Mail::fake();
    }

    private function api(): static
    {
        return $this->withToken(str_repeat('a', 64));
    }

    private function transmettre(): int
    {
        return $this->api()->postJson('/api/v1/dossiers', [
            'matricule' => 'EVC-26-0099', 'nom' => 'Awa Koné', 'email' => 'awa@evc.test',
            'type' => 'certificat', 'formation' => 'DG', 'details' => ['mention' => 'Très bien'],
        ])->assertCreated()->assertJson(['statut' => 'brouillon', 'mention' => 'Très bien', 'pdf_disponible' => false, 'pdf_sha256' => null])
            ->json('id');
    }

    private function publier(int $id): OfficialDocument
    {
        $doc = OfficialDocument::findOrFail($id);
        Storage::disk('local')->put('documents/essai.pdf', '%PDF-1.4 officiel');
        $doc->update(['status' => 'approuve', 'reference' => 'EVC-DG-2026-0099', 'issued_at' => '2026-12-29',
            'pdf_path' => 'documents/essai.pdf', 'pdf_sha256' => hash('sha256', '%PDF-1.4 officiel')]);
        app(DocumentWorkflow::class)->publish($doc, User::create(['name' => 'DG', 'email' => 'dg@evc.test',
            'password' => 'MotDePasse2026!', 'role' => 'direction', 'is_active' => true]));

        return $doc->fresh();
    }

    public function test_dossier_transmis_puis_suivi(): void
    {
        $id = $this->transmettre();
        $this->assertIsInt($id);
        $this->api()->getJson("/api/v1/dossiers/$id?matricule=EVC-26-0099")->assertOk()
            ->assertJson(['id' => $id, 'type' => 'certificat', 'formation' => 'DG', 'matricule' => 'EVC-26-0099', 'statut' => 'brouillon']);
        // Une nouvelle transmission retrouve le même dossier
        $this->api()->postJson('/api/v1/dossiers', ['matricule' => 'EVC-26-0099', 'nom' => 'Awa Koné', 'type' => 'certificat', 'formation' => 'DG'])
            ->assertOk()->assertJson(['id' => $id]);
    }

    public function test_acces_refuse_sans_jeton_ou_avec_un_autre_matricule(): void
    {
        $id = $this->transmettre();
        $this->api()->getJson("/api/v1/dossiers/$id?matricule=EVC-26-0001")->assertNotFound();
        $this->api()->getJson("/api/v1/dossiers/$id")->assertUnprocessable();
        $this->withToken('faux')->getJson("/api/v1/dossiers/$id?matricule=EVC-26-0099")->assertUnauthorized();
    }

    public function test_document_publie_pdf_integre_et_un_seul_mail(): void
    {
        $id = $this->transmettre();
        $doc = $this->publier($id);
        $this->api()->getJson("/api/v1/dossiers/$id?matricule=EVC-26-0099")->assertOk()
            ->assertJson(['statut' => 'publie', 'reference' => $doc->reference, 'delivre_le' => '2026-12-29',
                'pdf_disponible' => true, 'pdf_sha256' => $doc->pdf_sha256]);
        Mail::assertNotSent(\App\Mail\DocumentPublished::class);
        $url = "/api/v1/documents/{$doc->reference}/pdf";
        $this->assertSame('%PDF-1.4 officiel', $this->api()->get("$url?matricule=EVC-26-0099")->assertOk()->streamedContent());
        $this->api()->getJson("$url?matricule=EVC-26-0001")->assertNotFound();
        Storage::disk('local')->put($doc->pdf_path, '%PDF-1.4 modifié');
        $this->api()->getJson("$url?matricule=EVC-26-0099")->assertStatus(409);
    }

    public function test_pdf_refuse_avant_publication(): void
    {
        $id = $this->transmettre();
        OfficialDocument::whereKey($id)->update(['reference' => 'EVC-DG-2026-0098', 'status' => 'approuve']);
        $this->api()->getJson('/api/v1/documents/EVC-DG-2026-0098/pdf?matricule=EVC-26-0099')->assertStatus(409);
    }

    public function test_liste_des_documents_delivres(): void
    {
        $this->publier($this->transmettre());
        $this->api()->postJson('/api/v1/dossiers', ['matricule' => 'EVC-26-0100', 'nom' => 'Brouillon Seul', 'type' => 'certificat', 'formation' => 'CM'])->assertCreated();
        $r = $this->api()->getJson('/api/v1/documents?type=certificat')->assertOk()->assertJsonCount(1, 'documents')
            ->assertJson(['page' => 1, 'pages' => 1, 'total' => 1]);
        $r->assertJsonPath('documents.0.reference', 'EVC-DG-2026-0099')->assertJsonPath('documents.0.titulaire', 'Awa Koné')->assertJsonPath('documents.0.statut', 'publie');
        $this->assertStringNotContainsString('awa@evc.test', $r->getContent());   // aucune coordonnée dans la liste
        $this->api()->getJson('/api/v1/documents?type=attestation')->assertOk()->assertJsonCount(0, 'documents');
        $this->flushHeaders()->getJson('/api/v1/documents')->assertUnauthorized();
    }
}

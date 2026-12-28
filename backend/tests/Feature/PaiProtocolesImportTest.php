<?php

namespace Tests\Feature;

use App\Models\CategorieDocument;
use App\Models\PaiDossier;
use App\Models\Utilisateurs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaiProtocolesImportTest extends TestCase
{
    use RefreshDatabase;

    private string $fichier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fichier = sys_get_temp_dir() . '/protocoles_' . uniqid() . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->fichier);
        parent::tearDown();
    }

    private function dossier(string $code, ?array $protocole = null): PaiDossier
    {
        $rs = Utilisateurs::factory()->create();
        return PaiDossier::create([
            'titre' => "PAI — {$code}", 'nom_beneficiaire' => $code, 'code_client' => $code,
            'responsable_secteur_id' => $rs->id, 'categorie_id' => CategorieDocument::factory()->create()->id,
            'date_ouverture' => now()->toDateString(), 'cree_par_id' => $rs->id, 'protocole' => $protocole,
        ]);
    }

    private function ecrire(array $contenu): void
    {
        file_put_contents($this->fichier, json_encode($contenu));
    }

    public function test_remplit_le_protocole_retire_les_doutes_et_marque_a_relire(): void
    {
        $dossier = $this->dossier('CLI0001');
        $this->ecrire(['CLI0001' => ['beneficiaire' => ['nom' => 'DUPONT'], 'meta' => ['realisePar' => 'SALL Mamadou'], '_doutes' => ['page 2 illisible']]]);

        $this->artisan('pai:importer-protocoles', ['fichier' => $this->fichier])->assertSuccessful();

        $dossier->refresh();
        $this->assertSame('DUPONT', $dossier->protocole['beneficiaire']['nom']);
        $this->assertArrayNotHasKey('_doutes', $dossier->protocole);
        $this->assertTrue($dossier->protocole['meta']['importAutomatique']);
        $this->assertSame('SALL Mamadou', $dossier->protocole['meta']['realisePar']);
        $this->assertNotNull($dossier->protocole_maj_le);
        $this->assertNull($dossier->protocole_maj_par_id);
    }

    public function test_ne_remplace_jamais_un_protocole_deja_redige_sauf_demande(): void
    {
        $dossier = $this->dossier('CLI0002', ['beneficiaire' => ['nom' => 'ECRIT A LA MAIN']]);
        $this->ecrire(['CLI0002' => ['beneficiaire' => ['nom' => 'IMPORTE']]]);

        $this->artisan('pai:importer-protocoles', ['fichier' => $this->fichier])->assertSuccessful();
        $this->assertSame('ECRIT A LA MAIN', $dossier->fresh()->protocole['beneficiaire']['nom']);

        $this->artisan('pai:importer-protocoles', ['fichier' => $this->fichier, '--ecraser' => true])->assertSuccessful();
        $this->assertSame('IMPORTE', $dossier->fresh()->protocole['beneficiaire']['nom']);
    }

    public function test_reprend_l_identite_du_dossier_quand_le_document_n_en_donne_pas(): void
    {
        $dossier = $this->dossier('CLI0005');
        $dossier->update(['nom_beneficiaire' => 'Jean Pierre DUPONT']);
        $this->ecrire(['CLI0005' => ['beneficiaire' => ['nom' => '', 'prenom' => '', 'civilite' => 'M.']]]);

        $this->artisan('pai:importer-protocoles', ['fichier' => $this->fichier])->assertSuccessful();

        $benef = $dossier->fresh()->protocole['beneficiaire'];
        $this->assertSame('DUPONT', $benef['nom']);
        $this->assertSame('Jean Pierre', $benef['prenom']);
        $this->assertSame('M.', $benef['civilite']);
    }

    public function test_a_blanc_et_entrees_invalides(): void
    {
        $dossier = $this->dossier('CLI0003');
        $this->ecrire(['CLI0003' => ['beneficiaire' => ['nom' => 'X']], 'CLI9999' => ['beneficiaire' => ['nom' => 'Y']], 'CLI0004' => 'pas un protocole']);

        $this->artisan('pai:importer-protocoles', ['fichier' => $this->fichier, '--a-blanc' => true])->assertSuccessful();

        $this->assertNull($dossier->fresh()->protocole);
    }
}

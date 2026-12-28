<?php

namespace Tests\Feature;

use App\Http\Controllers\PaiController;
use App\Models\CategorieDocument;
use App\Models\PaiDossier;
use App\Models\Permission;
use App\Models\RoleUsers;
use App\Models\Utilisateurs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class PaiDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private string $source;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('docs');
        config(['filesystems.document_disk' => 'docs']);
        CategorieDocument::factory()->create(['libelle_cat' => PaiController::LIBELLE_CATEGORIE_DEFAUT]);
        $this->source = sys_get_temp_dir() . '/pai_test_' . uniqid();
    }

    protected function tearDown(): void
    {
        $this->supprimerDossier($this->source);
        parent::tearDown();
    }

    private function supprimerDossier(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        foreach (scandir($chemin) as $element) {
            if ($element === '.' || $element === '..') {
                continue;
            }
            is_dir("{$chemin}/{$element}") ? $this->supprimerDossier("{$chemin}/{$element}") : unlink("{$chemin}/{$element}");
        }
        rmdir($chemin);
    }

    private function classeur(): void
    {
        mkdir("{$this->source}/PAI clients/ABOUBERK Micheline - CLI0236", 0777, true);
        file_put_contents("{$this->source}/PAI clients/ABOUBERK Micheline - CLI0236/projet.pdf", '%PDF-1 premier');
        mkdir("{$this->source}/PAI clients/KRIM Ammara - CLI0126", 0777, true);
        file_put_contents("{$this->source}/PAI clients/KRIM Ammara - CLI0126/projet 1.pdf", '%PDF-1 un');
        file_put_contents("{$this->source}/PAI clients/KRIM Ammara - CLI0126/projet 2.pdf", '%PDF-1 deux');
        file_put_contents("{$this->source}/PAI clients/KRIM Ammara - CLI0126/Thumbs.db", 'ignoré');
        file_put_contents("{$this->source}/PAI clients/Clients sans PAI trouve.csv", 'Code;Client');

        file_put_contents("{$this->source}/responsables.csv", "\xEF\xBB\xBFCode;Responsable\nCLI0126;Ammara\nCLI0236;\n");
    }

    private function jeton(Utilisateurs $utilisateur): array
    {
        // Le garde garde en mémoire l'utilisateur de la requête précédente
        // dans un même test (et JWTAuth le jeton) : sans ça, tous les appels
        // s'exécuteraient au nom du premier.
        $this->app['auth']->forgetGuards();
        foreach (['tymon.jwt', 'tymon.jwt.auth', 'tymon.jwt.parser'] as $service) {
            $this->app->forgetInstance($service);
        }
        JWTAuth::clearResolvedInstance('tymon.jwt.auth');
        Auth::clearResolvedInstance('auth');
        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($utilisateur), 'Accept' => 'application/json'];
    }

    private function utilisateurAvecPermission(string $code): Utilisateurs
    {
        $utilisateur = Utilisateurs::factory()->create();
        $role = RoleUsers::factory()->create();
        $role->permissions()->attach(Permission::firstOrCreate(['code_perm' => $code], ['label_perm' => $code]));
        $utilisateur->roles()->attach($role);
        return $utilisateur;
    }

    private function administrateur(): Utilisateurs
    {
        $admin = Utilisateurs::factory()->create(['nom' => 'Admin Test']);
        $role = RoleUsers::factory()->create(['nom' => 'Administrator']);
        $admin->roles()->attach($role);
        return $admin;
    }

    public function test_import_cree_un_dossier_par_client_avec_ses_documents_et_le_bon_responsable(): void
    {
        $admin = $this->administrateur();
        $rs = Utilisateurs::factory()->create(['nom' => 'Ammara']);
        $this->classeur();

        $this->artisan('pai:importer-clients', ['source' => $this->source, '--responsables' => "{$this->source}/responsables.csv"])
            ->assertSuccessful();

        $this->assertSame(2, PaiDossier::count());

        $krim = PaiDossier::where('code_client', 'CLI0126')->firstOrFail();
        $this->assertSame('PAI — Ammara KRIM', $krim->titre);
        $this->assertSame('Ammara KRIM', $krim->nom_beneficiaire);
        $this->assertSame($rs->id, $krim->responsable_secteur_id);
        $this->assertSame(2, $krim->documents()->count(), 'Thumbs.db et le CSV ne sont pas des PAI');
        $this->assertTrue($krim->documents()->first()->pai_origine, "le document importé est le PAI d'origine");
        $this->assertNull($krim->date_cloture, 'un PAI ne se ferme jamais tout seul');

        $aboubek = PaiDossier::where('code_client', 'CLI0236')->firstOrFail();
        $this->assertSame('Micheline ABOUBERK', $aboubek->nom_beneficiaire);
        $this->assertSame($admin->id, $aboubek->responsable_secteur_id, 'responsable non identifié : compte par défaut');

        foreach ($krim->documents as $document) {
            Storage::disk('docs')->assertExists($document->chemin);
        }
    }

    public function test_la_categorie_est_retrouvee_par_son_code_meme_renommee(): void
    {
        // Production : la catégorie s'affiche « RS_GESTION_DOCUMENTAIRE », son code est resté le même.
        CategorieDocument::query()->update(['code' => PaiController::CODE_CATEGORIE_DEFAUT, 'libelle_cat' => 'RS_GESTION_DOCUMENTAIRE']);
        $this->administrateur();
        $this->classeur();

        $this->artisan('pai:importer-clients', ['source' => $this->source, '--responsables' => "{$this->source}/responsables.csv"])
            ->assertSuccessful();

        $this->assertSame(2, PaiDossier::count());
    }

    public function test_import_rejoue_ne_cree_ni_doublon_ni_ne_defait_une_reaffectation(): void
    {
        $this->administrateur();
        $autre = Utilisateurs::factory()->create();
        $this->classeur();
        $options = ['source' => $this->source, '--responsables' => "{$this->source}/responsables.csv"];

        $this->artisan('pai:importer-clients', $options)->assertSuccessful();
        PaiDossier::where('code_client', 'CLI0236')->update(['responsable_secteur_id' => $autre->id]);
        $this->artisan('pai:importer-clients', $options)->assertSuccessful();

        $this->assertSame(2, PaiDossier::count());
        $this->assertSame(3, \App\Models\PaiDocument::count());
        $this->assertSame($autre->id, PaiDossier::where('code_client', 'CLI0236')->value('responsable_secteur_id'));
    }

    public function test_import_a_blanc_n_ecrit_rien(): void
    {
        $this->administrateur();
        $this->classeur();

        $this->artisan('pai:importer-clients', ['source' => $this->source, '--responsables' => "{$this->source}/responsables.csv", '--a-blanc' => true])
            ->assertSuccessful();

        $this->assertSame(0, PaiDossier::count());
        $this->assertSame([], Storage::disk('docs')->allFiles());
    }

    public function test_import_depuis_un_zip(): void
    {
        $this->administrateur();
        $this->classeur();
        $zip = new \ZipArchive();
        $chemin = "{$this->source}/classeur.zip";
        $zip->open($chemin, \ZipArchive::CREATE);
        $zip->addFromString('PAI clients/DUPONT Jean Pierre - CLI0500/PIAA.pdf', '%PDF-1 zip');
        $zip->close();

        $this->artisan('pai:importer-clients', ['source' => $chemin, '--responsables' => "{$this->source}/responsables.csv"])
            ->assertSuccessful();

        $dossier = PaiDossier::where('code_client', 'CLI0500')->firstOrFail();
        $this->assertSame('Jean Pierre DUPONT', $dossier->nom_beneficiaire);
        $this->assertSame(1, $dossier->documents()->count());
    }

    public function test_le_dossier_et_ses_documents_ne_s_ouvrent_qu_avec_gerer_pai(): void
    {
        $this->administrateur();
        // Le responsable du dossier lui-même n'ouvre rien sans la permission.
        $rs = Utilisateurs::factory()->create(['nom' => 'Ammara']);
        $habilite = $this->utilisateurAvecPermission('gerer_pai');
        $this->classeur();
        $this->artisan('pai:importer-clients', ['source' => $this->source, '--responsables' => "{$this->source}/responsables.csv"]);
        $dossier = PaiDossier::where('code_client', 'CLI0126')->firstOrFail();
        $this->assertSame($rs->id, $dossier->responsable_secteur_id);
        $document = $dossier->documents()->first();

        $this->get("/api/pai/{$dossier->id}/documents/{$document->id}", $this->jeton($habilite))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->get("/api/pai/{$dossier->id}/documents/{$document->id}", $this->jeton($rs))->assertForbidden();
        $this->getJson("/api/pai/{$dossier->id}", $this->jeton($rs))->assertForbidden();

        $detail = $this->getJson("/api/pai/{$dossier->id}", $this->jeton($habilite))->assertOk();
        $this->assertCount(2, $detail->json('documents'));
        $this->assertArrayNotHasKey('chemin', $detail->json('documents.0'), "le chemin de stockage ne sort jamais de l'API");
    }

    public function test_la_liste_est_visible_par_tous_sans_rien_de_sensible(): void
    {
        $this->administrateur();
        $habilite = $this->utilisateurAvecPermission('gerer_pai');
        $simple = Utilisateurs::factory()->create();
        $dossier = PaiDossier::create([
            'titre' => 'PAI — Liste', 'nom_beneficiaire' => 'Liste', 'responsable_secteur_id' => $habilite->id,
            'categorie_id' => CategorieDocument::first()->id, 'date_ouverture' => now()->toDateString(), 'cree_par_id' => $habilite->id,
            'description' => 'Situation de la personne', 'protocole' => ['sante' => ['pathologies' => 'confidentiel']],
        ]);

        $liste = $this->getJson('/api/pai', $this->jeton($simple))->assertOk();
        $this->assertSame(['PAI — Liste'], array_column($liste->json(), 'titre'));
        $this->assertNull($liste->json('0.description'), 'la description ne sort pas pour qui ne peut pas ouvrir');
        $this->assertArrayNotHasKey('protocole', $liste->json('0'));
        $this->assertArrayNotHasKey('documents', $liste->json('0'));
        $this->getJson('/api/pai/compteurs', $this->jeton($simple))->assertOk()->assertJson(['dossiers_actifs' => 1]);

        $this->getJson("/api/pai/{$dossier->id}", $this->jeton($simple))->assertForbidden();
        $this->putJson("/api/pai/{$dossier->id}/protocole", ['protocole' => ['sante' => []]], $this->jeton($simple))->assertForbidden();

        $this->assertSame('Situation de la personne', $this->getJson('/api/pai', $this->jeton($habilite))->assertOk()->json('0.description'));
        $this->getJson("/api/pai/{$dossier->id}", $this->jeton($habilite))->assertOk();
    }

    public function test_ajout_et_suppression_exigent_gerer_pai(): void
    {
        $this->administrateur();
        $gestionnaire = $this->utilisateurAvecPermission('gerer_pai');
        $simple = Utilisateurs::factory()->create();
        $dossier = PaiDossier::create([
            'titre' => 'PAI — Test', 'nom_beneficiaire' => 'Test', 'responsable_secteur_id' => $gestionnaire->id,
            'categorie_id' => CategorieDocument::first()->id, 'date_ouverture' => now()->toDateString(), 'cree_par_id' => $gestionnaire->id,
        ]);
        $pdf = fn () => UploadedFile::fake()->createWithContent('pai.pdf', '%PDF-1 contenu');

        $this->post("/api/pai/{$dossier->id}/documents", ['document' => $pdf()], $this->jeton($simple))->assertForbidden();

        $this->post("/api/pai/{$dossier->id}/documents", ['document' => $pdf()], $this->jeton($gestionnaire))->assertCreated();
        $this->post("/api/pai/{$dossier->id}/documents", ['document' => $pdf()], $this->jeton($gestionnaire))
            ->assertStatus(422)->assertJsonPath('error', 'Ce document est déjà joint à ce dossier.');
        $this->post("/api/pai/{$dossier->id}/documents", ['document' => UploadedFile::fake()->create('virus.exe', 10)], $this->jeton($gestionnaire))
            ->assertStatus(422);

        $document = $dossier->documents()->firstOrFail();
        $this->assertFalse($document->pai_origine, "une pièce jointe à la main n'est pas le PAI d'origine");
        $this->delete("/api/pai/{$dossier->id}/documents/{$document->id}", [], $this->jeton($simple))->assertForbidden();
        $this->delete("/api/pai/{$dossier->id}/documents/{$document->id}", [], $this->jeton($gestionnaire))->assertOk();
        $this->assertSame(0, $dossier->documents()->count());
        Storage::disk('docs')->assertMissing($document->chemin);
    }
}

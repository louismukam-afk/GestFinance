<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\VirementVacataireController;
use App\Http\Controllers\Admin\BulletinVacataireController;
use App\Models\{banque, entite, BiometrieImport, HeureRealiseeEnseignant, personnel, VirementVacataire};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VirementVacataireTest extends TestCase
{
    private $import;
    private $personnel;
    private $controller;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('personnels', function (Blueprint $t) { $t->id(); $t->string('nom'); $t->string('niveau_etude')->nullable(); $t->integer('id_banque')->nullable(); $t->timestamps(); });
        Schema::create('banques', function (Blueprint $t) { $t->id(); $t->string('nom_banque'); $t->timestamps(); });
        Schema::create('entites', function (Blueprint $t) { $t->id(); $t->string('nom_entite'); $t->timestamps(); });
        foreach (['cours_enseignants', 'seance_cours'] as $table) { Schema::create($table, fn(Blueprint $t) => $t->id()); }
        (require database_path('migrations/2026_05_09_000019_create_biometrie_decompte_tables.php'))->up();
        Schema::table('biometrie_imports', fn(Blueprint $t) => $t->string('type_import')->nullable());
        foreach (['2026_11_19_000002_create_taux_impots_table.php', '2026_11_19_000003_add_id_taux_impot_to_personnels_table.php', '2026_11_19_000004_create_virements_vacataires_tables.php'] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        (require database_path('migrations/2026_11_20_000001_add_requetes_vacataires.php'))->up();
        (require database_path('migrations/2026_11_20_000002_add_type_requete_to_heures.php'))->up();
        banque::create(['nom_banque' => 'CCA']); banque::create(['nom_banque' => 'CBC']);
        entite::create(['nom_entite' => 'Institut Superieur Hintel']); entite::create(['nom_entite' => 'Centre de Formation Hintel']);
        $this->personnel = personnel::create(['nom' => 'Enseignant test', 'niveau_etude' => '001 234', 'id_banque' => 1]);
        $this->import = BiometrieImport::create(['date_debut' => '2026-10-01', 'date_fin' => '2026-10-31', 'type_import' => 'cours']);
        HeureRealiseeEnseignant::create([
            'id_biometrie_import' => $this->import->id, 'id_personnel' => $this->personnel->id,
            'id_cours_enseignant' => 1, 'id_seance_cours' => 1, 'id_programme_specialite' => 1,
            'id_cycle' => 1, 'id_filiere' => 1, 'id_niveau' => 1, 'id_specialite' => 1,
            'id_annee_academique' => 1, 'id_entite' => 1, 'id_plage_horaire' => 1,
            'date_seance' => '2026-10-01', 'jour_semaine' => 4,
            'heure_debut_prevue' => '08:00:00', 'heure_fin_prevue' => '16:00:00',
            'duree_prevue' => 8, 'duree_realisee' => 6, 'montant_taux' => 3000, 'montant_total' => 18000,
        ]);
        $this->app['view']->share('errors', new \Illuminate\Support\ViewErrorBag());
        $this->controller = new VirementVacataireController();
    }

    private function data(array $override = []): array
    {
        $data = ['id_entite' => 1, 'id_banque' => 1, 'personnels' => [$this->personnel->id],
            'modele' => 'ish', 'agence' => 'Etoudi', 'compte_debit' => '001-002', 'motif' => 'Paie octobre 2026',
            'date_ordre' => '2026-11-19', 'lieu' => 'Yaounde', 'signataire' => 'Direction',
            'fonction_signataire' => 'La Directrice', 'confirmation' => '1'];
        $data = array_replace($data, $override);
        $data['empreinte'] = $this->controller->create(new Request($data), $this->import)->getData()['empreinte'];

        return $data;
    }

    public function test_validated_order_deducts_fees_and_pdf_uses_immutable_snapshot(): void
    {
        $data = $this->data(['transfert' => [1 => 1], 'frais' => [1 => 3500]]);
        $this->controller->store(Request::create('/', 'POST', $data), $this->import);
        $etat = VirementVacataire::firstOrFail();
        $ligne = $etat->lignes->first();
        $this->assertEquals(12000, $ligne->brut_fiscal);
        $this->assertEquals(660, $ligne->impot);
        $this->assertEquals(11340, $ligne->net_avant_frais);
        $this->assertEquals(7840, $ligne->net_a_payer);
        $this->assertSame('001 234', $ligne->compte);
        $this->personnel->update(['nom' => 'Nouveau nom', 'niveau_etude' => '999']);
        HeureRealiseeEnseignant::query()->update(['montant_total' => 1]);
        $this->assertSame('Enseignant test', $etat->fresh()->lignes->first()->nom);
        $this->assertStringContainsString('7 840,00', $this->controller->show($etat)->render());
        foreach (['ish', 'cef'] as $modele) {
            $etat->modele = $modele;
            $pdf = $this->controller->pdf($etat);
            $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        }
    }

    public function test_order_introduction_uses_archived_entity_bank_and_debit_account(): void
    {
        $this->controller->store(Request::create('/', 'POST', $this->data([
            'id_banque' => 2, 'inclure_autres' => 1, 'compte_debit' => 'COMPTE-987', 'motif' => 'Paiement des cours',
        ])), $this->import);
        $etat = VirementVacataire::firstOrFail()->load('lignes');
        $html = view('Admin.EmploiTemps.virements.pdf', [
            'etat' => $etat, 'total' => $etat->lignes->sum('net_a_payer'), 'totalLettres' => 'test',
        ])->render();
        foreach ([$this->controller->show($etat)->render(), $html] as $document) {
            $this->assertStringContainsString('Institut Superieur Hintel autorise CBC, agence d’Etoudi', $document);
            $this->assertStringContainsString('<strong>COMPTE-987</strong>', $document);
            $this->assertStringContainsString('dont les noms figurent sur la liste ci-dessous. Paiement des cours', $document);
        }
        $this->assertLessThan(strpos($html, 'Paiement des cours'), strpos($html, 'Institut Superieur Hintel autorise CBC'));
        $this->assertStringContainsString('ORDRE DE VIREMENT DES SALAIRES', $html);
        $this->assertLessThan(strpos($html, '<table class="liste">'), strpos($html, 'Paiement des cours'));
    }

    public function test_filters_prevent_wrong_bank_or_entity_and_allow_explicit_other_bank(): void
    {
        $wrong = $this->controller->create(new Request(['id_entite' => 1, 'id_banque' => 2]), $this->import)->getData();
        $this->assertCount(0, $wrong['lignes']);
        $other = $this->controller->create(new Request(['id_entite' => 1, 'id_banque' => 2, 'inclure_autres' => 1]), $this->import)->getData();
        $this->assertCount(1, $other['lignes']);
        $request = new Request(['id_entite' => 1, 'id_banque' => 1]);
        $this->app->instance('request', $request);
        $this->assertStringContainsString('Sans compte confirme', $this->controller->create($request, $this->import)->render());
        foreach ([['id_entite' => 2], ['id_banque' => 2], ['personnels' => [999]], ['frais' => [1 => 12000], 'transfert' => [1 => 1]], ['comptes' => [1 => '']], ['confirmation' => '0']] as $override) {
            try {
                $this->controller->store(Request::create('/', 'POST', $this->data($override)), $this->import);
                $this->fail('Validation attendue');
            } catch (ValidationException $exception) { $this->assertNotEmpty($exception->errors()); }
        }
        $this->assertSame(0, VirementVacataire::count());
    }

    public function test_paid_initial_import_cannot_be_reconsolidated_cleared_or_deleted(): void
    {
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $controller = new \App\Http\Controllers\Admin\BiometrieHeureController();
        foreach (['consolider', 'clearConsolidation', 'destroy'] as $action) {
            try { $controller->$action($this->import); $this->fail('Import avec ordre valide doit rester fige'); }
            catch (ValidationException $e) { $this->assertArrayHasKey('import', $e->errors()); }
        }
        $this->assertSame(1, $this->import->heures_realisees()->count());
        $this->assertNotNull($this->import->fresh());
    }

    public function test_absent_account_requires_confirmation_and_duplicate_period_is_blocked(): void
    {
        $data = $this->data(['comptes' => [1 => ''], 'sans_compte' => [1 => 1], 'frais' => [1 => 3500]]);
        $this->controller->store(Request::create('/', 'POST', $data), $this->import);
        $ligne = VirementVacataire::first()->lignes->first();
        $this->assertTrue($ligne->sans_compte_confirme);
        $this->assertEquals(0, $ligne->frais_transfert);
        $this->assertEquals(11340, $ligne->net_a_payer);
        try {
            $this->controller->store(Request::create('/', 'POST', $data), $this->import);
            $this->fail('Doublon attendu');
        } catch (ValidationException $exception) { $this->assertArrayHasKey('personnels', $exception->errors()); }
        $this->assertSame(1, VirementVacataire::count());
    }

    public function test_stale_calculations_are_not_validated(): void
    {
        $data = $this->data();
        HeureRealiseeEnseignant::query()->update(['montant_total' => 20000]);
        $this->expectException(ValidationException::class);
        $this->controller->store(Request::create('/', 'POST', $data), $this->import);
    }

    public function test_distinct_sessions_in_overlapping_imports_can_have_separate_orders(): void
    {
        $premier = $this->import;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $premier);
        $second = $premier->replicate();
        $second->save();
        $heure = $premier->heures_realisees()->first()->replicate();
        $heure->id_biometrie_import = $second->id;
        $heure->id_seance_cours = 2;
        $heure->date_seance = '2026-10-02';
        $heure->save();
        $this->import = $second;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $second);
        $this->assertSame(2, VirementVacataire::count());
        $this->assertEquals(11340, VirementVacataire::latest('id')->first()->lignes->first()->net_a_payer);
    }

    public function test_duplicate_session_in_another_entity_cannot_be_paid_again(): void
    {
        $premier = $this->import;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $premier);
        $second = $premier->replicate();
        $second->save();
        $heure = $premier->heures_realisees()->first()->replicate();
        $heure->id_biometrie_import = $second->id;
        $heure->id_entite = 2;
        $heure->save();
        $this->import = $second;
        try { $this->controller->store(Request::create('/', 'POST', $this->data(['id_entite' => 2])), $second); $this->fail('Une seance payee ne peut etre payee a nouveau'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('personnels', $e->errors()); }
        $this->assertSame(1, VirementVacataire::count());
    }

    public function test_second_import_consolidates_newly_scheduled_sessions_only(): void
    {
        $this->preparerCoursManuel();
        Schema::table('personnels', fn(Blueprint $t) => $t->string('nom_biometrie')->nullable());
        Schema::table('plage_horaires', fn(Blueprint $t) => $t->string('statut')->default('actif'));
        (require database_path('migrations/2026_05_09_000020_create_biometrie_personnel_mappings_table.php'))->up();
        (require database_path('migrations/2026_05_11_000023_create_discipline_personnels_table.php'))->up();
        $this->personnel->update(['nom_biometrie' => 'Enseignant test']);
        $this->import->update(['date_fin' => '2026-10-02']);
        $this->import->heures_realisees()->delete();
        $second = $this->import->replicate();
        $second->save();
        foreach ([$this->import, $second] as $import) {
            foreach (['2026-10-01 08:00:00', '2026-10-01 16:00:00', '2026-10-02 12:45:00', '2026-10-02 14:45:00'] as $date) {
                \App\Models\BiometriePointage::create(['id_biometrie_import' => $import->id, 'nom_biometrie' => 'Enseignant test', 'date_heure_pointage' => $date]);
            }
        }
        $controller = new \App\Http\Controllers\Admin\BiometrieHeureController();
        $controller->consolider($this->import);
        $this->assertEquals([1], $this->import->heures_realisees()->pluck('id_seance_cours')->all());
        DB::table('plage_horaires')->insert(['id' => 2, 'libelle' => 'Vendredi', 'type_plage' => 'cours', 'heure_debut' => '12:45', 'heure_fin' => '14:45', 'statut' => 'actif']);
        DB::table('seance_cours')->insert(['id' => 2, 'id_cours_enseignant' => 1, 'id_plage_horaire' => 2, 'jour_semaine' => 5]);
        $controller->consolider($second);
        $this->assertEquals([2], $second->heures_realisees()->pluck('id_seance_cours')->all());
        $this->assertEquals(2, $second->heures_realisees()->first()->duree_realisee);
        $rapport = session()->get('rapports_consolidation.'.$second->id);
        $this->assertSame('reussite', $rapport['statut']);
        $this->assertCount(1, $rapport['traitees']);
        $this->assertCount(1, $rapport['ignorees']);
        $this->assertStringStartsWith('%PDF-', $controller->rapportConsolidation($second)->getContent());
        $controller->consolider($second);
        $this->assertSame(1, $second->heures_realisees()->count());
        $this->assertSame(1, $this->import->heures_realisees()->count());
        $troisieme = $second->replicate();
        $troisieme->save();
        foreach ($second->pointages as $pointage) {
            $copie = $pointage->replicate();
            $copie->id_biometrie_import = $troisieme->id;
            $copie->save();
        }
        $controller->consolider($troisieme);
        $this->assertSame(0, $troisieme->heures_realisees()->count());
        DB::table('plage_horaires')->insert(['id' => 3, 'libelle' => 'Chevauchement', 'type_plage' => 'cours', 'heure_debut' => '09:00', 'heure_fin' => '11:00', 'statut' => 'actif']);
        DB::table('seance_cours')->insert(['id' => 3, 'id_cours_enseignant' => 1, 'id_plage_horaire' => 3, 'jour_semaine' => 4]);
        $autre = personnel::create(['nom' => 'Autre enseignant', 'nom_biometrie' => 'Autre enseignant', 'type_personnel' => 'vacataire']);
        $autreCours = (array) DB::table('cours_enseignants')->where('id', 1)->first();
        $autreCours['id'] = 2; $autreCours['id_personnel'] = $autre->id;
        DB::table('cours_enseignants')->insert($autreCours);
        DB::table('seance_cours')->insert(['id' => 4, 'id_cours_enseignant' => 2, 'id_plage_horaire' => 3, 'jour_semaine' => 4]);
        $ancienne = $this->import->heures_realisees()->first()->replicate();
        $ancienne->id_personnel = $autre->id; $ancienne->id_cours_enseignant = 2; $ancienne->id_seance_cours = 10;
        $ancienne->save();
        \App\Models\BiometriePointage::create(['id_biometrie_import' => $second->id, 'nom_biometrie' => 'Autre enseignant', 'date_heure_pointage' => '2026-10-01 09:00:00']);
        try { $controller->consolider($second); $this->fail('La plage chevauche une seance consolidee'); }
        catch (ValidationException $e) {
            $this->assertArrayHasKey('import', $e->errors());
            $message = implode(' ', $e->errors()['import']);
            $this->assertStringContainsString('Enseignant test', $message);
            $this->assertStringContainsString('Autre enseignant', $message);
            $this->assertStringContainsString('09:00-11:00', $message);
            $this->assertStringContainsString('08:00-16:00', $message);
            $this->assertStringContainsString('import #'.$this->import->id, $message);
        }
        $this->assertEquals([2], $second->heures_realisees()->pluck('id_seance_cours')->all());
        $rapport = session()->get('rapports_consolidation.'.$second->id);
        $this->assertSame('echec', $rapport['statut']);
        $this->assertStringContainsString('Autre enseignant', implode(' ', $rapport['erreurs']));
        $html = view('Admin.EmploiTemps.biometrie.rapport_consolidation_pdf', compact('rapport'))->render();
        $this->assertStringContainsString('aucune des séances traitées', $html);
        $this->assertStringStartsWith('%PDF-', $controller->rapportConsolidation($second)->getContent());
    }

    public function test_class_schedule_prevents_overlapping_teachers_only_on_actual_scheduled_days(): void
    {
        $this->preparerCoursManuel();
        DB::table('plage_horaires')->insert([
            ['id' => 2, 'libelle' => 'Partielle', 'type_plage' => 'cours', 'heure_debut' => '15:00', 'heure_fin' => '17:00'],
            ['id' => 3, 'libelle' => 'Apres', 'type_plage' => 'cours', 'heure_debut' => '16:00', 'heure_fin' => '18:00'],
        ]);
        $programme = new \App\Models\ProgrammeSpecialite(['id_specialite' => 1, 'id_cycle' => 1, 'id_filiere' => 1,
            'id_niveau' => 1, 'id_annee_academique' => 1, 'id_entite' => 1]);
        $verifier = new \ReflectionMethod(\App\Http\Controllers\Admin\CoursEnseignantController::class, 'assertNoClassConflict');
        $controller = new \App\Http\Controllers\Admin\CoursEnseignantController();
        $data = ['statut' => 'actif', 'date_debut' => '2026-10-01', 'date_fin' => '2026-10-15',
            'seances' => [['jour_semaine' => 4, 'id_plage_horaire' => 2]]];
        try { $verifier->invoke($controller, $data, $programme); $this->fail('La classe est deja occupee'); }
        catch (ValidationException $e) {
            $this->assertStringContainsString('Enseignant test', $e->errors()['seances'][0]);
            $this->assertStringContainsString('08:00', $e->errors()['seances'][0]);
        }
        $data['seances'][0]['id_plage_horaire'] = 3;
        $verifier->invoke($controller, $data, $programme); // Les plages adjacentes ne se chevauchent pas.
        $data['seances'][0]['id_plage_horaire'] = 2;
        $data['date_debut'] = '2026-10-02'; $data['date_fin'] = '2026-10-07';
        $verifier->invoke($controller, $data, $programme); // Il n'y a pas de jeudi dans la periode commune.
        $data['date_debut'] = '2026-10-01'; $data['date_fin'] = '2026-10-15';
        $verifier->invoke($controller, $data, $programme, 1); // Modification du meme cours.
        $autreClasse = clone $programme; $autreClasse->id_specialite = 2;
        $verifier->invoke($controller, $data, $autreClasse);
        $this->assertTrue(true);
    }

    public function test_complementary_file_import_reports_and_keeps_new_session_days(): void
    {
        $this->preparerCoursManuel();
        Schema::table('personnels', fn(Blueprint $t) => $t->string('nom_biometrie')->nullable());
        Schema::table('plage_horaires', fn(Blueprint $t) => $t->string('statut')->default('actif'));
        (require database_path('migrations/2026_05_09_000020_create_biometrie_personnel_mappings_table.php'))->up();
        $this->personnel->update(['nom_biometrie' => 'Enseignant test']);
        $this->import->update(['date_fin' => '2026-10-02']);
        DB::table('plage_horaires')->insert(['id'=>2,'libelle'=>'Vendredi','type_plage'=>'cours','heure_debut'=>'12:45','heure_fin'=>'14:45','statut'=>'actif']);
        DB::table('seance_cours')->insert(['id'=>2,'id_cours_enseignant'=>1,'id_plage_horaire'=>2,'jour_semaine'=>5]);
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('reimport.csv', "Department,Name,No,Date/Time\nCompany,Enseignant test,,01/10/2026 08:00:00\nCompany,Enseignant test,,01/10/2026 16:00:00\nCompany,Enseignant test,,02/10/2026 12:45:00\nCompany,Enseignant test,,02/10/2026 14:45:00\nCompany,Inconnu,,02/10/2026 12:00:00\n");
        $request = new Request(['date_debut'=>'2026-10-01','date_fin'=>'2026-10-02','import_complementaire'=>'1'], [], [], [], ['fichier'=>$file]);
        $controller = new \App\Http\Controllers\Admin\BiometrieHeureController();
        $controller->store($request);
        $second = BiometrieImport::latest('id')->firstOrFail();
        try {
            $this->assertSame(3, $second->pointages()->count());
            $this->assertSame(1, $second->pointages()->whereNull('id_personnel')->count());
            $rapport = session()->get('rapports_chargement.'.$second->id);
            $this->assertEquals(2, $rapport['ecartes']);
            $this->assertEqualsCanonicalizing(['deja_consolidee', 'a_traiter'], collect($rapport['lignes'])->pluck('etat')->all());
            $this->assertStringStartsWith('%PDF-', $controller->rapportChargement($second)->getContent());
        } finally { \Illuminate\Support\Facades\File::delete(public_path($second->fichier)); }
    }

    public function test_custom_fee_for_other_bank_and_overlapping_import_protection(): void
    {
        $data = $this->data(['id_banque' => 2, 'inclure_autres' => 1, 'transfert' => [1 => 1], 'frais' => [1 => 1500.25]]);
        $this->controller->store(Request::create('/', 'POST', $data), $this->import);
        $ligne = VirementVacataire::first()->lignes->first();
        $this->assertEquals(9840, $ligne->net_a_payer);
        $this->assertEquals(0.25, $ligne->details[0]['ajustement_arrondi_virement']);
        $this->assertEquals(2, VirementVacataire::first()->id_banque);
        $autre = $this->import->replicate();
        $autre->save();
        $heure = HeureRealiseeEnseignant::first()->replicate();
        $heure->id_biometrie_import = $autre->id;
        $heure->save();
        $this->import = $autre;
        try {
            $this->controller->store(Request::create('/', 'POST', $this->data()), $autre);
            $this->fail('Une periode chevauchante doit etre bloquee.');
        } catch (ValidationException $exception) { $this->assertArrayHasKey('personnels', $exception->errors()); }
        $this->assertEquals(1, VirementVacataire::count());
    }

    public function test_pdf_rounds_each_archived_amount_up_and_sums_the_rounded_lines(): void
    {
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $etat = VirementVacataire::firstOrFail();
        $ligne = $etat->lignes()->firstOrFail();
        $ligne->update(['net_a_payer' => 1000.01]);
        $seconde = $ligne->replicate();
        $seconde->id_personnel = 999;
        $seconde->net_a_payer = 2000.01;
        $seconde->save();
        $response = $this->controller->pdf($etat);
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $etat->load('lignes');
        $total = $etat->lignes->sum(fn ($item) => ceil((float) $item->net_a_payer));
        $html = view('Admin.EmploiTemps.virements.pdf', ['etat' => $etat, 'total' => $total,
            'totalLettres' => (new \App\Services\MontantEnLettres())->francs($total), 'arrondiArchive' => true])->render();
        $this->assertStringContainsString('1 001</td>', $html);
        $this->assertStringContainsString('2 001</td>', $html);
        $this->assertStringContainsString('3 002</th>', $html);
        $this->assertStringContainsString('valeurs archivees restent inchangees', $html);
        $this->assertEquals(1000.01, $ligne->fresh()->net_a_payer);
    }

    public function test_guest_cannot_access_orders(): void
    {
        $this->get(route('virements_vacataires.index'))->assertRedirect(route('login'));
        $this->post(route('virements_vacataires.store', $this->import), [])->assertRedirect(route('login'));
        $this->get(route('virements_vacataires.historique'))->assertRedirect(route('login'));
        $this->get(route('bulletins_vacataires.show', $this->import))->assertRedirect(route('login'));
    }

    public function test_history_filters_saved_orders_and_reopens_pdf(): void
    {
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $view = $this->controller->historique(new Request(['date_debut' => '2026-11-01', 'date_fin' => '2026-11-30', 'id_entite' => 1, 'id_banque' => 1, 'recherche' => 'Enseignant', 'id_import' => $this->import->id]));
        $this->assertEquals(1, $view->getData()['etats']->total());
        $this->assertStringContainsString('OV-1', $view->render());
        foreach ([['id_banque' => 2], ['id_entite' => 2], ['date_fin' => '2026-10-31'], ['recherche' => 'Introuvable'], ['id_import' => 999]] as $filtre) {
            $this->assertEquals(0, $this->controller->historique(new Request($filtre))->getData()['etats']->total());
        }
        $this->expectException(ValidationException::class);
        $this->controller->historique(new Request(['date_debut' => '2026-12-01', 'date_fin' => '2026-11-01']));
    }

    public function test_provisional_bulletins_per_import_include_hours_and_sanction(): void
    {
        $controller = new BulletinVacataireController();
        $view = $controller->show($this->import);
        $bulletin = $view->getData()['bulletins']->first();
        $this->assertSame('Provisoire', $bulletin['statut']);
        $this->assertEquals(11340, $bulletin['net_a_payer']);
        $detail = $bulletin['entites']->first()['details'][0];
        $this->assertEquals(8, $detail['heures_prevues']);
        $this->assertEquals(6, $detail['heures_realisees']);
        $this->assertEquals(6000, $detail['sanction_retenue']);
        $this->assertStringContainsString('Tous les bulletins PDF', $view->render());
        $pdf = $controller->pdf(new Request(['id_personnel' => $this->personnel->id]), $this->import);
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertStringContainsString('inline', $pdf->headers->get('Content-Disposition'));
    }

    public function test_validated_bulletins_preserve_fees_and_historical_hours(): void
    {
        $this->controller->store(Request::create('/', 'POST', $this->data(['transfert' => [1 => 1], 'frais' => [1 => 3500]])), $this->import);
        HeureRealiseeEnseignant::query()->update(['duree_realisee' => 1, 'montant_total' => 1]);
        $this->personnel->update(['nom' => 'Nouveau nom', 'niveau_etude' => '999']);
        $controller = new BulletinVacataireController();
        $b = $controller->show($this->import)->getData()['bulletins']->first();
        $this->assertSame('Valide', $b['statut']);
        $this->assertSame('Enseignant test', $b['nom']);
        $this->assertEquals(7840, $b['net_a_payer']);
        $this->assertEquals(3500, $b['frais_transfert']);
        $this->assertEquals(6, $b['entites']->first()['details'][0]['heures_realisees']);
        $this->assertSame('001 234', $b['entites']->first()['compte']);
        $this->assertStringStartsWith('%PDF-', $controller->pdf(new Request(), $this->import)->getContent());
    }

    public function test_legacy_archive_without_hours_still_produces_bulletin(): void
    {
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $ligne = VirementVacataire::first()->lignes->first();
        $ligne->update(['details' => [['mois' => '2026-10', 'taux' => 5.5, 'brut_fiscal' => 12000, 'impot' => 660, 'net_avant_frais' => 11340]]]);
        HeureRealiseeEnseignant::query()->delete();
        $controller = new BulletinVacataireController();
        $b = $controller->show($this->import)->getData()['bulletins']->first();
        $this->assertSame('Valide', $b['statut']);
        $this->assertArrayNotHasKey('heures_realisees', $b['entites']->first()['details'][0]);
        $html = view('Admin.EmploiTemps.bulletins_vacataires.pdf', ['import' => $this->import, 'bulletins' => collect([$b])])->render();
        $this->assertStringContainsString('Detail des heures non archive', $html);
        $this->assertStringStartsWith('%PDF-', $controller->pdf(new Request(), $this->import)->getContent());
    }

    public function test_bulletin_cannot_target_another_teacher(): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        (new BulletinVacataireController())->pdf(new Request(['id_personnel' => 999]), $this->import);
    }

    public function test_permanent_attendance_import_does_not_produce_course_bulletins(): void
    {
        $this->import->update(['type_import' => 'permanent']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        (new BulletinVacataireController())->show($this->import);
    }

    private function ajouterEnseignant(string $nom, ?int $banque, ?string $compte): personnel
    {
        $p = personnel::create(['nom' => $nom, 'id_banque' => $banque, 'niveau_etude' => $compte]);
        $this->ajouterHeure($p->id, 1);

        return $p;
    }

    private function preparerCoursManuel(): void
    {
        Schema::table('personnels', fn(Blueprint $t) => $t->string('type_personnel')->default('vacataire'));
        Schema::create('programme_specialites', fn(Blueprint $t) => $t->id());
        Schema::create('taux_horaires', function (Blueprint $t) {
            $t->id(); $t->string('libelle'); $t->decimal('montant', 12, 2); $t->string('statut'); $t->boolean('par_defaut'); $t->timestamps();
        });
        Schema::create('plage_horaires', function (Blueprint $t) {
            $t->id(); $t->string('libelle'); $t->string('type_plage'); $t->time('heure_debut'); $t->time('heure_fin');
        });
        Schema::table('cours_enseignants', function (Blueprint $t) {
            foreach (['id_personnel','id_programme_specialite','id_taux_horaire','id_salle','id_cycle','id_filiere','id_niveau','id_specialite','id_annee_academique','id_entite'] as $c) { $t->integer($c)->nullable(); }
            $t->string('statut'); $t->date('date_debut'); $t->date('date_fin'); $t->timestamps();
        });
        Schema::table('seance_cours', function (Blueprint $t) { $t->integer('id_cours_enseignant'); $t->integer('id_plage_horaire'); $t->integer('jour_semaine'); $t->timestamps(); });
        DB::table('taux_horaires')->insert(['id'=>1,'libelle'=>'Cours','montant'=>3000,'statut'=>'actif','par_defaut'=>1]);
        DB::table('plage_horaires')->insert(['id'=>1,'libelle'=>'Cours','type_plage'=>'cours','heure_debut'=>'08:00','heure_fin'=>'16:00']);
        DB::table('cours_enseignants')->insert(['id'=>1,'id_personnel'=>$this->personnel->id,'id_programme_specialite'=>1,'id_taux_horaire'=>1,
            'id_cycle'=>1,'id_filiere'=>1,'id_niveau'=>1,'id_specialite'=>1,'id_annee_academique'=>1,'id_entite'=>1,
            'statut'=>'actif','date_debut'=>'2026-10-01','date_fin'=>'2026-10-31']);
        DB::table('seance_cours')->insert(['id'=>1,'id_cours_enseignant'=>1,'id_plage_horaire'=>1,'jour_semaine'=>4]);
    }

    private function nouvelleRequete(): BiometrieImport
    {
        (new \App\Http\Controllers\Admin\RequeteVacataireController())->store(new Request([
            'id_import_parent' => $this->import->id, 'mois_requete' => '2026-10', 'motif_requete' => 'Presence justifiee et heures rectifiees',
        ]));
        return BiometrieImport::where('type_import', 'requete')->latest('id')->firstOrFail();
    }

    private function saisirHeures(BiometrieImport $import, string $fin, string $decision = 'conserver'): void
    {
        (new \App\Http\Controllers\Admin\BiometrieHeureController())->manualStore(new Request([
            'id_biometrie_import'=>$import->id,'id_cours_enseignant'=>1,'id_seance_cours'=>1,'date_seance'=>'2026-10-01',
            'heure_debut_reelle'=>'08:00','heure_fin_reelle'=>$fin,'observation'=>'Correction apres examen de la requete','decision_sanction'=>$decision,
            'type_requete' => $decision === 'lever' ? 'absence_justifiee' : 'presence_manuelle',
        ]));
    }

    public function test_retard_manuel_tolere_cinq_minutes_et_paye_le_temps_realise_au_dela(): void
    {
        $this->preparerCoursManuel();
        $requete = $this->nouvelleRequete();
        $controller = new \App\Http\Controllers\Admin\BiometrieHeureController();
        foreach (['08:01' => 8.0, '08:05' => 8.0, '08:06' => 7.9] as $debut => $attendu) {
            $controller->manualStore(new Request([
                'id_biometrie_import' => $requete->id, 'id_cours_enseignant' => 1, 'id_seance_cours' => 1,
                'date_seance' => '2026-10-01', 'heure_debut_reelle' => $debut, 'heure_fin_reelle' => '16:00',
                'observation' => 'Pointages verifies', 'type_requete' => 'presence_manuelle',
            ]));
            $heure = $requete->heures_realisees()->firstOrFail();
            $this->assertEquals($attendu, $heure->duree_realisee);
            $this->assertTrue($heure->sanction_annulee);
            $total = (new \App\Services\DecompteHeuresEnseignant())->totaux(collect([$heure]))->first();
            $this->assertEquals($attendu * 3000, $total['montant_total']);
        }
        $controller->manualStore(new Request([
            'id_biometrie_import' => $requete->id, 'id_cours_enseignant' => 1, 'id_seance_cours' => 1,
            'date_seance' => '2026-10-01', 'heure_debut_reelle' => '08:06', 'heure_fin_reelle' => '15:00',
            'observation' => 'Pointages verifies', 'type_requete' => 'presence_manuelle',
        ]));
        $heure = $requete->heures_realisees()->firstOrFail();
        $this->assertEquals(6.9, $heure->duree_realisee);
        $this->assertEquals(20700, (new \App\Services\DecompteHeuresEnseignant())->totaux(collect([$heure]))->first()['montant_total']);
    }

    public function test_historique_propose_details_et_global_limites_a_enseignant(): void
    {
        $this->preparerCoursManuel();
        $autre = personnel::create(['nom' => 'Autre enseignant', 'niveau_etude' => '002', 'id_banque' => 1]);
        $copie = $this->import->heures_realisees()->first()->replicate();
        $copie->id_personnel = $autre->id;
        $copie->id_seance_cours = 2;
        $copie->save();
        $request = new Request(['id_personnel' => $this->personnel->id, 'date_debut' => '2026-09-28', 'date_fin' => '2026-10-31']);
        $html = (new \App\Http\Controllers\Admin\HistoriqueEnseignantController())->index($request)->render();
        foreach (['detail' => 'Détail des heures', 'totaux' => 'Rapport global'] as $tableau => $libelle) {
            $url = route('biometrie_heures.pdf', ['id_biometrie_import' => $this->import->id,
                'id_personnel' => $this->personnel->id, 'tableau' => $tableau]);
            $this->assertStringContainsString(htmlspecialchars($url, ENT_QUOTES, 'UTF-8'), $html);
            $this->assertStringContainsString($libelle, $html);
        }
        $pdf = \Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('setPaper')->once()->andReturnSelf();
        $pdf->shouldReceive('stream')->once()->andReturn(response('pdf'));
        \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('loadView')->once()
            ->withArgs(function ($vue, $data) {
                return $vue === 'Admin.EmploiTemps.biometrie.pdf'
                    && $data['heures']->pluck('id_personnel')->unique()->values()->all() === [$this->personnel->id];
            })->andReturn($pdf);
        $resultat = (new \App\Http\Controllers\Admin\BiometrieHeureController())->exportPdf(new Request([
            'id_biometrie_import' => $this->import->id, 'id_personnel' => $this->personnel->id, 'tableau' => 'detail',
        ]));
        $this->assertSame('pdf', $resultat->getContent());
    }

    public function test_consolidation_retard_cinq_et_six_minutes(): void
    {
        $this->preparerCoursManuel();
        Schema::table('personnels', fn(Blueprint $t) => $t->string('nom_biometrie')->nullable());
        Schema::table('plage_horaires', fn(Blueprint $t) => $t->string('statut')->default('actif'));
        (require database_path('migrations/2026_05_09_000020_create_biometrie_personnel_mappings_table.php'))->up();
        (require database_path('migrations/2026_05_11_000023_create_discipline_personnels_table.php'))->up();
        DB::table('plage_horaires')->where('id', 1)->update(['heure_fin' => '10:00']);
        $this->personnel->update(['nom_biometrie' => 'Enseignant test']);
        $this->import->update(['date_fin' => '2026-10-01']);
        $this->import->heures_realisees()->delete();
        $controller = new \App\Http\Controllers\Admin\BiometrieHeureController();
        foreach (['08:05' => 2.0, '08:06' => 1.9] as $debut => $attendu) {
            $this->import->pointages()->delete();
            foreach ([$debut, '10:00'] as $heure) {
                \App\Models\BiometriePointage::create(['id_biometrie_import' => $this->import->id,
                    'nom_biometrie' => 'Enseignant test', 'date_heure_pointage' => '2026-10-01 '.$heure.':00']);
            }
            $controller->consolider($this->import);
            $heure = $this->import->heures_realisees()->firstOrFail();
            $this->assertEquals($attendu, $heure->duree_realisee);
            $this->assertEquals($attendu * 3000, (new \App\Services\DecompteHeuresEnseignant())->totaux(collect([$heure]))->first()['montant_total']);
        }
    }

    public function test_manual_corrections_require_request_and_unpaid_teacher_can_reach_payment(): void
    {
        $this->preparerCoursManuel();
        $controller = new \App\Http\Controllers\Admin\BiometrieHeureController();
        $view = $controller->manualCreate(new Request(['id_biometrie_import'=>$this->import->id]));
        $this->assertContains($this->import->id, $view->getData()['imports']->pluck('id')->all());
        $this->assertStringContainsString('Reutiliser un import / dossier', $view->render());
        try { $this->saisirHeures($this->import, '15:00'); $this->fail('Une correction doit passer par un dossier'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('import', $e->errors()); }
        $parent = $this->import;
        $this->import = $this->nouvelleRequete();
        $this->saisirHeures($this->import, '15:00');
        $this->assertEquals(7, $this->import->heures_realisees()->first()->duree_realisee);
        $this->assertEquals(6, $parent->heures_realisees()->first()->duree_realisee);
        $this->assertEquals(5670, $controller->impotsImport($this->import)->getData()['lignes']->first()['net']);
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $this->assertEquals(5670, VirementVacataire::first()->lignes->first()->net_a_payer);
        $this->assertStringStartsWith('%PDF-', (new BulletinVacataireController())->pdf(new Request(), $this->import)->getContent());
    }

    public function test_after_request_pays_only_delta_preserves_initial_rate_and_freezes_original(): void
    {
        $this->preparerCoursManuel();
        $this->controller->store(Request::create('/', 'POST', $this->data(['transfert'=>[1=>1], 'frais'=>[1=>3500]])), $this->import);
        $initial = VirementVacataire::first();
        \App\Models\TauxImpot::query()->update(['taux'=>20]);
        $requete = $this->nouvelleRequete();
        $this->saisirHeures($requete, '16:00');
        $form = (new \App\Http\Controllers\Admin\BiometrieHeureController())->manualCreate(new Request(['id_biometrie_import'=>$requete->id]));
        $this->assertStringContainsString('Nature de la requete', $form->render());
        $this->assertEquals(6, $this->import->heures_realisees()->first()->duree_realisee);
        $lignes = (new \App\Services\PaieImportVacataire())->lignes($requete);
        $this->assertEquals(12000, $lignes->first()['brut_fiscal']);
        $this->assertEquals(660, $lignes->first()['impot']);
        $this->assertEquals(11340, $lignes->first()['net_avant_frais']);
        $parent = $this->import;
        $this->import = $requete;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $requete);
        $correctif = VirementVacataire::latest('id')->first();
        $this->assertSame('requete', $correctif->nature);
        $this->assertEquals($parent->id, $correctif->id_import_parent);
        $this->assertEquals(11340, $correctif->lignes->first()->net_a_payer);
        $this->assertEquals(7840, $initial->fresh()->lignes->first()->net_a_payer);
        $this->assertStringStartsWith('%PDF-', $this->controller->pdf($correctif)->getContent());
        $this->assertStringStartsWith('%PDF-', (new BulletinVacataireController())->pdf(new Request(), $requete)->getContent());
        $history = $this->controller->historique(new Request(['nature'=>'requete','id_import'=>$parent->id,'id_entite'=>1,'id_banque'=>1,'mois_requete'=>'2026-10']))->getData();
        $this->assertEquals(1, $history['etats']->total());
        $this->assertEquals(11340, $history['totaux']->net);
        try { $this->saisirHeures($parent, '16:00'); $this->fail('La paie initiale validee doit rester figee'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('import', $e->errors()); }
    }

    public function test_request_restores_earned_hours_and_actually_deducted_sanction_without_unrelated_teacher(): void
    {
        $travail = $this->import->heures_realisees()->first();
        $travail->update(['duree_prevue' => 4, 'duree_realisee' => 4, 'montant_total' => 12000]);
        $absence = $travail->replicate();
        $absence->fill(['id_seance_cours' => 2, 'duree_prevue' => 2, 'duree_realisee' => 0, 'montant_total' => 0]);
        $absence->save();
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $requete = $this->nouvelleRequete();
        foreach ([$travail, $absence] as $source) {
            $copie = $source->replicate();
            $copie->id_biometrie_import = $requete->id;
            if ($source->id === $absence->id) {
                $copie->fill(['type_requete' => 'presence_manuelle', 'duree_avant_requete' => 0,
                    'montant_avant_requete' => 0, 'sanction_avant_requete' => 6000,
                    'duree_realisee' => 2, 'montant_total' => 6000]);
            }
            $copie->save();
        }
        $autre = personnel::create(['nom' => 'Enseignant sans requete', 'niveau_etude' => '123', 'id_banque' => 1]);
        $copie = $travail->replicate();
        $copie->fill(['id_biometrie_import' => $requete->id, 'id_personnel' => $autre->id, 'id_seance_cours' => 3]);
        $copie->save();
        $lignes = (new \App\Services\PaieImportVacataire())->lignes($requete);
        $this->assertCount(1, $lignes);
        $this->assertSame($this->personnel->id, $lignes->first()['id_personnel']);
        $this->assertEquals(12000, $lignes->first()['brut_fiscal']);
        $this->assertEquals(11340, $lignes->first()['net_avant_frais']);
        $this->assertCount(1, (new \App\Services\BulletinsVacataires())->pourImport($requete));
    }

    public function test_unpaid_initial_import_and_request_have_separate_amounts(): void
    {
        $travail = $this->import->heures_realisees()->first();
        $travail->update(['duree_prevue' => 8, 'duree_realisee' => 8, 'montant_total' => 24000]);
        $absence = $travail->replicate();
        $absence->fill(['id_seance_cours' => 2, 'duree_prevue' => 4, 'duree_realisee' => 0, 'montant_total' => 0]);
        $absence->save();
        $requete = $this->nouvelleRequete();
        foreach ([$travail, $absence] as $source) {
            $copie = $source->replicate();
            $copie->id_biometrie_import = $requete->id;
            if ($source->id === $absence->id) {
                $copie->fill(['type_requete' => 'presence_manuelle', 'duree_avant_requete' => 0,
                    'montant_avant_requete' => 0, 'sanction_avant_requete' => 12000,
                    'duree_realisee' => 4, 'montant_total' => 12000]);
            }
            $copie->save();
        }
        $service = new \App\Services\PaieImportVacataire();
        $initial = $service->lignes($this->import)->first();
        $complement = $service->lignes($requete)->first();
        $this->assertEquals(12000, $initial['brut_fiscal']);
        $this->assertEquals(11340, $initial['net_avant_frais']);
        $this->assertEquals(24000, $complement['brut_fiscal']);
        $this->assertEquals(22680, $complement['net_avant_frais']);
        $this->assertTrue($complement['details'][0]['base_initiale_isolee']);
    }

    public function test_regularisation_globale_paie_initial_non_vire_et_empeche_double_paiement(): void
    {
        $requete = $this->nouvelleRequete();
        $requete->update(['observations' => '[REGULARISATION_DROIT_INTEGRAL]']);
        $copie = $this->import->heures_realisees()->first()->replicate();
        $copie->fill(['id_biometrie_import' => $requete->id, 'type_requete' => 'retard_regularise',
            'sanction_annulee' => true, 'duree_avant_requete' => 6, 'montant_avant_requete' => 18000,
            'sanction_avant_requete' => 6000]);
        $copie->save();
        $ligne = (new \App\Services\PaieImportVacataire())->lignes($requete)->first();
        $this->assertEquals(18000, $ligne['brut_fiscal']);
        $this->assertFalse($ligne['details'][0]['base_initiale_isolee']);
        $parent = $this->import;
        $this->import = $requete;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $requete);
        $this->import = $parent;
        try {
            $this->controller->store(Request::create('/', 'POST', $this->data()), $parent);
            $this->fail('Le salaire initial deja inclus dans la regularisation ne peut pas etre paye deux fois.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('personnels', $e->errors());
        }
    }

    public function test_rapport_regularisation_inclut_requete_anterieure_non_viree(): void
    {
        $ancienne = $this->nouvelleRequete();
        $globale = $this->nouvelleRequete();
        $globale->update(['observations' => '[REGULARISATION_DROIT_INTEGRAL]']);
        $ancienne->update(['observations' => '[REGROUPE_DANS_IMPORT:'.$globale->id.']']);
        $source = $this->import->heures_realisees()->first()->replicate();
        $source->fill(['id_biometrie_import' => $ancienne->id, 'type_requete' => 'presence_manuelle',
            'sanction_avant_requete' => 0, 'sanction_annulee' => true]);
        $source->save();
        $copie = $source->replicate();
        $copie->id_biometrie_import = $globale->id;
        $copie->save();
        $nonConcerne = $source->replicate();
        $nonConcerne->fill(['id_biometrie_import' => $globale->id, 'id_personnel' => 999,
            'id_seance_cours' => 99, 'type_requete' => 'presence_manuelle']);
        $nonConcerne->save();
        $heures = $globale->heures_realisees()->get();
        $filtrees = (new \App\Services\RapportImportBiometrie())->heuresPourRapport($heures, $globale);
        $this->assertCount(1, $filtrees->whereNotNull('type_requete'));
        $this->assertSame([$this->personnel->id], $filtrees->pluck('id_personnel')->unique()->values()->all());
        $this->assertSame('presence_manuelle', $filtrees->first()->type_requete);
    }

    public function test_dossier_regroupe_ne_peut_plus_preparer_un_nouvel_ordre(): void
    {
        $requete = $this->nouvelleRequete();
        $requete->update(['observations' => '[REGROUPE_DANS_IMPORT:99]']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->controller->create(new Request(), $requete);
    }

    public function test_legacy_order_does_not_refund_a_sanction_that_was_never_deducted(): void
    {
        $this->import->update(['date_debut' => '2026-09-01']);
        $travail = $this->import->heures_realisees()->first();
        $travail->update(['duree_prevue' => 4, 'duree_realisee' => 4, 'montant_total' => 12000]);
        $absence = $travail->replicate();
        $absence->fill(['id_seance_cours' => 2, 'date_seance' => '2026-09-29', 'duree_prevue' => 2, 'duree_realisee' => 0, 'montant_total' => 0]);
        $absence->save();
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $this->assertEquals(12000, VirementVacataire::first()->lignes->first()->brut_fiscal);
        (new \App\Http\Controllers\Admin\RequeteVacataireController())->store(new Request([
            'id_import_parent' => $this->import->id, 'mois_requete' => '2026-09', 'motif_requete' => 'Presence attestee',
        ]));
        $requete = BiometrieImport::where('type_import', 'requete')->latest('id')->firstOrFail();
        $copie = $absence->replicate();
        $copie->fill(['id_biometrie_import' => $requete->id, 'type_requete' => 'presence_manuelle',
            'duree_avant_requete' => 0, 'montant_avant_requete' => 0, 'sanction_avant_requete' => 6000,
            'duree_realisee' => 2, 'montant_total' => 6000]);
        $copie->save();
        $ligne = (new \App\Services\PaieImportVacataire())->lignes($requete)->first();
        $this->assertEquals(6000, $ligne['brut_fiscal']);
        $this->assertEquals(5670, $ligne['net_avant_frais']);
        $this->assertEquals(12000, VirementVacataire::first()->lignes->first()->brut_fiscal);
    }

    public function test_successive_requests_cannot_repay_the_same_supplement(): void
    {
        $this->preparerCoursManuel();
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $parent = $this->import;
        $premiere = $this->nouvelleRequete();
        $this->saisirHeures($premiere, '15:00');
        $this->import = $premiere;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $premiere);
        $this->assertEquals(5670, VirementVacataire::latest('id')->first()->lignes->first()->net_a_payer);
        $this->import = $parent;
        $seconde = $this->nouvelleRequete();
        $this->saisirHeures($seconde, '15:00');
        $this->assertEquals(0, (new \App\Services\PaieImportVacataire())->lignes($seconde)->first()['net_avant_frais']);
        $this->import = $seconde;
        try { $this->controller->store(Request::create('/', 'POST', $this->data()), $seconde); $this->fail('Complement nul'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('personnels', $e->errors()); }
        $this->saisirHeures($seconde, '16:00');
        $this->assertEquals(5670, (new \App\Services\PaieImportVacataire())->lignes($seconde)->first()['net_avant_frais']);
        $this->controller->store(Request::create('/', 'POST', $this->data()), $seconde);
        $this->assertEquals(22680, \App\Models\LigneVirementVacataire::sum('net_avant_frais'));
    }

    public function test_teacher_without_punches_or_consolidation_can_claim_attested_hours_once(): void
    {
        $this->preparerCoursManuel();
        $parent = $this->import;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $parent);
        $enseignant = personnel::create(['nom' => 'Enseignant sans pointage', 'type_personnel' => 'vacataire', 'niveau_etude' => '987', 'id_banque' => 1]);
        DB::table('cours_enseignants')->where('id', 1)->update(['id_personnel' => $enseignant->id]);
        $requete = $this->nouvelleRequete();
        $controller = new \App\Http\Controllers\Admin\BiometrieHeureController();
        $base = ['id_biometrie_import' => $requete->id, 'id_cours_enseignant' => 1, 'id_seance_cours' => 1,
            'date_seance' => '2026-10-01', 'presence_import' => 'absent', 'type_requete' => 'presence_manuelle',
            'heure_debut_reelle' => '08:00', 'heure_fin_reelle' => '12:00', 'observation' => 'Releve administratif : panne electrique'];
        $reference = $controller->referenceRequete(new Request($base), $requete)->getData(true);
        $this->assertTrue($reference['sans_consolidation']);
        $controller->manualStore(new Request($base));
        $heure = $requete->heures_realisees()->where('id_personnel', $enseignant->id)->firstOrFail();
        $this->assertEquals(4, $heure->duree_realisee);
        $this->assertEquals(0, $heure->sanction_avant_requete);
        $this->assertTrue($heure->sanction_annulee);
        $ligne = (new \App\Services\PaieImportVacataire())->lignes($requete)->first();
        $this->assertEquals(12000, $ligne['brut_fiscal']);
        $this->assertEquals(11340, $ligne['net_avant_frais']);
        $this->personnel = $enseignant;
        $this->import = $requete;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $requete);
        $this->assertEquals(11340, VirementVacataire::latest('id')->first()->lignes->first()->net_a_payer);
        $this->import = $parent;
        $seconde = $this->nouvelleRequete();
        $base['id_biometrie_import'] = $seconde->id;
        $controller->manualStore(new Request($base));
        $this->assertEquals(0, (new \App\Services\PaieImportVacataire())->lignes($seconde)->first()['net_avant_frais']);
    }

    public function test_no_punches_still_reuses_existing_consolidation_and_its_sanction(): void
    {
        $this->preparerCoursManuel();
        $requete = $this->nouvelleRequete();
        (new \App\Http\Controllers\Admin\BiometrieHeureController())->manualStore(new Request([
            'id_biometrie_import' => $requete->id, 'id_cours_enseignant' => 1, 'id_seance_cours' => 1,
            'date_seance' => '2026-10-01', 'presence_import' => 'absent', 'type_requete' => 'presence_manuelle',
            'heure_debut_reelle' => '08:00', 'heure_fin_reelle' => '16:00', 'observation' => 'Panne electrique',
        ]));
        $heure = $requete->heures_realisees()->firstOrFail();
        $this->assertEquals(6, $heure->duree_avant_requete);
        $this->assertEquals(6000, $heure->sanction_avant_requete);
        $this->assertEquals(8, $heure->duree_realisee);
        $this->assertEquals(12000, (new \App\Services\PaieImportVacataire())->lignes($requete)->first()['brut_fiscal']);
    }

    public function test_attested_outage_restores_paid_period_hours_and_actual_sanction_only_once(): void
    {
        $this->preparerCoursManuel();
        $this->import->heures_realisees()->update(['duree_prevue' => 2, 'duree_realisee' => 0, 'montant_total' => 0, 'heure_fin_prevue' => '10:00:00']);
        $autres = $this->import->heures_realisees()->first()->replicate();
        $autres->fill(['id_seance_cours' => 2, 'duree_prevue' => 6, 'duree_realisee' => 6, 'montant_total' => 18000,
            'heure_debut_prevue' => '10:00:00', 'heure_fin_prevue' => '16:00:00']);
        $autres->save();
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $requete = $this->nouvelleRequete();
        (new \App\Http\Controllers\Admin\BiometrieHeureController())->manualStore(new Request([
            'id_biometrie_import' => $requete->id, 'id_cours_enseignant' => 1, 'id_seance_cours' => 1,
            'date_seance' => '2026-10-01', 'presence_import' => 'absent', 'type_requete' => 'presence_manuelle',
            'heure_debut_reelle' => '08:00', 'heure_fin_reelle' => '10:00', 'observation' => 'Presence attestee, panne',
        ]));
        $heure = $requete->heures_realisees()->where('id_seance_cours', 1)->firstOrFail();
        $this->assertEquals(6000, $heure->sanction_avant_requete);
        $ligne = (new \App\Services\PaieImportVacataire())->lignes($requete)->first();
        $this->assertEquals(12000, $ligne['brut_fiscal']); // 6000 d'heures et 6000 de sanction levee.
        $this->assertEquals(11340, $ligne['net_avant_frais']);
    }

    public function test_teacher_presence_selection_is_checked_against_imported_punches(): void
    {
        $this->preparerCoursManuel();
        $requete = $this->nouvelleRequete();
        \App\Models\BiometriePointage::create(['id_biometrie_import' => $this->import->id,
            'id_personnel' => $this->personnel->id, 'date_heure_pointage' => '2026-10-01 08:00:00']);
        $data = ['id_biometrie_import' => $requete->id, 'id_cours_enseignant' => 1, 'id_seance_cours' => 1,
            'date_seance' => '2026-10-01', 'presence_import' => 'absent', 'type_requete' => 'presence_manuelle',
            'heure_debut_reelle' => '08:00', 'heure_fin_reelle' => '12:00', 'observation' => 'Justificatif'];
        try { (new \App\Http\Controllers\Admin\BiometrieHeureController())->manualStore(new Request($data)); $this->fail('Pointage existant'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('presence_import', $e->errors()); }
        $this->assertSame(0, $requete->heures_realisees()->count());
    }

    public function test_request_can_be_created_for_import_without_any_consolidation(): void
    {
        $this->preparerCoursManuel();
        $this->import->heures_realisees()->delete();
        $requete = $this->nouvelleRequete();
        (new \App\Http\Controllers\Admin\BiometrieHeureController())->manualStore(new Request([
            'id_biometrie_import' => $requete->id, 'id_cours_enseignant' => 1, 'id_seance_cours' => 1,
            'date_seance' => '2026-10-01', 'presence_import' => 'absent', 'type_requete' => 'presence_manuelle',
            'heure_debut_reelle' => '08:00', 'heure_fin_reelle' => '12:00', 'observation' => 'Panne electrique',
        ]));
        $this->assertEquals(12000, (new \App\Services\PaieImportVacataire())->lignes($requete)->first()['brut_fiscal']);
    }

    public function test_request_rejects_wrong_month_and_employee_without_initial_order(): void
    {
        $this->preparerCoursManuel();
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        try {
            (new \App\Http\Controllers\Admin\RequeteVacataireController())->store(new Request(['id_import_parent'=>$this->import->id,'mois_requete'=>'2026-11','motif_requete'=>'Test']));
            $this->fail('Mois hors periode');
        } catch (ValidationException $e) { $this->assertArrayHasKey('mois_requete', $e->errors()); }
        $requete = $this->nouvelleRequete();
        $hors = personnel::create(['nom'=>'Sans ordre initial','type_personnel'=>'vacataire']);
        DB::table('cours_enseignants')->where('id',1)->update(['id_personnel'=>$hors->id]);
        try { $this->saisirHeures($requete, '16:00'); $this->fail('Pas de droit initial'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('id_cours_enseignant', $e->errors()); }
        $this->assertEquals(0, $requete->heures_realisees()->count());
    }

    public function test_waiving_sanction_refunds_only_sanction_without_inventing_worked_hours(): void
    {
        $this->preparerCoursManuel();
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $requete = $this->nouvelleRequete();
        $this->saisirHeures($requete, '14:00', 'lever');
        $heure = $requete->heures_realisees()->first();
        $this->assertEquals(6, $heure->duree_realisee);
        $this->assertTrue($heure->sanction_annulee);
        $ligne = (new \App\Services\PaieImportVacataire())->lignes($requete)->first();
        $this->assertEquals(6000, $ligne['brut_fiscal']);
        $this->assertEquals(330, $ligne['impot']);
        $this->assertEquals(5670, $ligne['net_avant_frais']);
        $this->import = $requete;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $requete);
        $this->assertEquals(5670, VirementVacataire::latest('id')->first()->lignes->first()->net_a_payer);
    }

    public function test_zero_initial_entitlement_can_be_reviewed_without_initial_order_and_cannot_be_paid_twice(): void
    {
        $this->preparerCoursManuel();
        $this->import->heures_realisees()->update(['duree_realisee' => 4, 'montant_total' => 12000]);
        $parent = $this->import;
        $requete = $this->nouvelleRequete();
        $this->saisirHeures($requete, '12:00', 'lever');
        $this->assertEquals(4, $requete->heures_realisees()->first()->duree_realisee);
        $this->assertEquals(4, $parent->heures_realisees()->first()->duree_realisee);
        $this->assertFalse($parent->heures_realisees()->first()->sanction_annulee);
        $ligne = (new \App\Services\PaieImportVacataire())->lignes($requete)->first();
        $this->assertEquals(12000, $ligne['brut_fiscal']);
        $this->assertEquals(660, $ligne['impot']);
        $this->assertEquals(11340, $ligne['net_avant_frais']);
        $this->import = $requete;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $requete);
        $this->assertSame('requete', VirementVacataire::first()->nature);
        $this->assertStringStartsWith('%PDF-', (new BulletinVacataireController())->pdf(new Request(), $requete)->getContent());
        try { $this->saisirHeures($parent, '16:00'); $this->fail('La source du paiement correctif doit rester protegee'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('import', $e->errors()); }
        \App\Models\TauxImpot::query()->update(['taux' => 20]);
        $this->import = $parent;
        $seconde = $this->nouvelleRequete();
        $this->saisirHeures($seconde, '12:00', 'lever');
        $this->assertEquals(0, (new \App\Services\PaieImportVacataire())->lignes($seconde)->first()['net_avant_frais']);
        $this->import = $seconde;
        try { $this->controller->store(Request::create('/', 'POST', $this->data()), $seconde); $this->fail('Complement deja couvert'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('personnels', $e->errors()); }
        $this->assertSame(1, VirementVacataire::count());
    }

    public function test_unpaid_positive_entitlement_can_be_reviewed_and_paid_only_once(): void
    {
        $this->preparerCoursManuel();
        $requete = $this->nouvelleRequete();
        $this->saisirHeures($requete, '14:00', 'lever');
        $parent = $this->import;
        $this->import = $requete;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $requete);
        $this->assertEquals(5670, VirementVacataire::first()->lignes->first()->net_a_payer);
        $this->import = $parent;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $parent);
        $this->assertEquals(11340, VirementVacataire::latest('id')->first()->lignes->first()->net_a_payer);
        $this->assertSame(2, VirementVacataire::count());
    }

    public function test_zero_worked_hours_can_be_kept_when_waiving_a_sanction(): void
    {
        $this->preparerCoursManuel();
        $this->import->heures_realisees()->update(['duree_realisee' => 0, 'montant_total' => 0]);
        $requete = $this->nouvelleRequete();
        $this->saisirHeures($requete, '08:00', 'lever');
        $heure = $requete->heures_realisees()->first();
        $this->assertEquals(0, $heure->duree_realisee);
        $this->assertTrue($heure->sanction_annulee);
        $this->assertEquals(0, (new \App\Services\PaieImportVacataire())->lignes($requete)->first()['net_avant_frais']);
    }

    public function test_manual_form_context_matches_posted_import_after_validation_error(): void
    {
        $this->preparerCoursManuel();
        $requete = $this->nouvelleRequete();
        session()->flashInput(['id_biometrie_import' => $this->import->id, 'decision_sanction' => 'lever']);
        $form = (new \App\Http\Controllers\Admin\BiometrieHeureController())->manualCreate(new Request(['id_biometrie_import' => $requete->id]));
        $this->assertEquals($this->import->id, $form->getData()['selectedImport']->id);
        $this->assertStringNotContainsString('id="decisionSanction"', $form->render());
    }

    public function test_three_claim_scenarios_restore_penalty_and_only_pay_attested_hours(): void
    {
        $this->preparerCoursManuel();
        $this->import->heures_realisees()->update([
            'duree_prevue' => 2, 'duree_realisee' => 0, 'montant_total' => 0,
            'heure_fin_prevue' => '10:00:00', 'heure_debut_reelle' => null, 'heure_fin_reelle' => null,
        ]);
        $travaillees = $this->import->heures_realisees()->first()->replicate();
        $travaillees->fill(['id_seance_cours' => 2, 'duree_prevue' => 6, 'duree_realisee' => 6,
            'montant_total' => 18000, 'heure_debut_prevue' => '10:00:00', 'heure_fin_prevue' => '16:00:00']);
        $travaillees->save();
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $requete = $this->nouvelleRequete();
        $controller = new \App\Http\Controllers\Admin\BiometrieHeureController();
        $base = ['id_biometrie_import' => $requete->id, 'id_cours_enseignant' => 1, 'id_seance_cours' => 1,
            'date_seance' => '2026-10-01', 'observation' => 'Releve administratif verifie par la direction'];
        // Une justification doit ignorer meme des horaires de travail envoyes par erreur.
        $controller->manualStore(new Request($base + ['type_requete' => 'absence_justifiee', 'heure_debut_reelle' => '08:00', 'heure_fin_reelle' => '10:00']));
        $heure = $requete->heures_realisees()->where('id_seance_cours', 1)->first();
        $this->assertEquals(0, $heure->duree_realisee);
        $this->assertNull($heure->heure_debut_reelle);
        $this->assertEquals(6000, $heure->sanction_avant_requete);
        $this->assertEquals(6000, (new \App\Services\PaieImportVacataire())->lignes($requete)->first()['brut_fiscal']);
        foreach (['presence_manuelle', 'pointage_incomplet'] as $type) {
            $controller->manualStore(new Request($base + ['type_requete' => $type, 'heure_debut_reelle' => '08:00', 'heure_fin_reelle' => '10:00']));
            $heure = $heure->fresh();
            $this->assertEquals(2, $heure->duree_realisee);
            $this->assertSame($type, $heure->type_requete);
            $this->assertEquals(0, $heure->duree_avant_requete);
            $this->assertEquals(6000, $heure->montant_total);
            $ligne = (new \App\Services\PaieImportVacataire())->lignes($requete)->first();
            $this->assertEquals(12000, $ligne['brut_fiscal']);
            $this->assertEquals(11340, $ligne['net_avant_frais']);
        }
        $this->assertEquals(0, $this->import->heures_realisees()->where('id_seance_cours', 1)->first()->duree_realisee);
    }

    public function test_justified_absence_reimburses_only_the_unpaid_sanction_once(): void
    {
        $this->preparerCoursManuel();
        $this->import->heures_realisees()->update([
            'duree_prevue' => 2, 'duree_realisee' => 0, 'montant_total' => 0,
            'heure_fin_prevue' => '10:00:00', 'heure_debut_reelle' => null, 'heure_fin_reelle' => null,
        ]);
        $autresHeures = $this->import->heures_realisees()->first()->replicate();
        $autresHeures->fill(['id_seance_cours' => 2, 'duree_prevue' => 6, 'duree_realisee' => 6,
            'montant_total' => 18000, 'heure_debut_prevue' => '10:00:00', 'heure_fin_prevue' => '16:00:00']);
        $autresHeures->save();

        $parent = $this->import;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $parent);
        $ordreInitial = VirementVacataire::firstOrFail();
        $this->assertEquals(12000, $ordreInitial->lignes->first()->brut_fiscal);

        $requete = $this->nouvelleRequete();
        $this->saisirHeures($requete, '10:00', 'lever');
        $absence = $requete->heures_realisees()->where('id_seance_cours', 1)->firstOrFail();
        $this->assertEquals(0, $absence->duree_realisee);
        $this->assertEquals(0, $absence->montant_total);
        $this->assertEquals(6000, $absence->sanction_avant_requete);
        $this->assertTrue($absence->sanction_annulee);
        $ligne = (new \App\Services\PaieImportVacataire())->lignes($requete)->first();
        $this->assertEquals(6000, $ligne['brut_fiscal']);
        $this->assertEquals(330, $ligne['impot']);
        $this->assertEquals(5670, $ligne['net_avant_frais']);

        $this->import = $requete;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $requete);
        $this->assertEquals(5670, VirementVacataire::latest('id')->firstOrFail()->lignes->first()->net_a_payer);
        $this->assertEquals(12000, $ordreInitial->fresh()->lignes->first()->brut_fiscal);

        $this->import = $parent;
        $seconde = $this->nouvelleRequete();
        $this->saisirHeures($seconde, '10:00', 'lever');
        $this->assertEquals(0, (new \App\Services\PaieImportVacataire())->lignes($seconde)->first()['net_avant_frais']);
        $this->import = $seconde;
        try {
            $this->controller->store(Request::create('/', 'POST', $this->data()), $seconde);
            $this->fail('La meme sanction ne doit pas etre restituee deux fois.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('personnels', $e->errors());
        }
        $this->assertSame(2, VirementVacataire::count());
    }

    public function test_request_tracking_filters_imports_and_edits_correction_and_motif(): void
    {
        $this->preparerCoursManuel();
        $parent = $this->import;
        $requete = $this->nouvelleRequete();
        $this->saisirHeures($requete, '14:00', 'lever');
        $correction = $requete->heures_realisees()->whereNotNull('type_requete')->firstOrFail();
        $correction->created_at = \Carbon\Carbon::parse('2026-11-15 14:35:00');
        $correction->save();
        $controller = new \App\Http\Controllers\Admin\RequeteVacataireController();
        $request = new Request(['id_import_parent' => $parent->id]);
        $this->app->instance('request', $request);
        $data = $controller->index($request)->getData();
        $this->assertCount(1, $data['requetes']);
        $this->assertSame($requete->id, $data['requetes']->first()->id);
        $this->assertStringContainsString('Modifier', $controller->index($request)->render());
        $this->assertStringContainsString('Date de saisie', $controller->index($request)->render());
        $this->assertStringContainsString('15/11/2026 14:35', $controller->index($request)->render());
        $this->assertStringContainsString('01/10/2026', $controller->index($request)->render());
        $controller->update(new Request(['motif_requete' => 'Certificat medical verifie']), $requete);
        $this->assertSame('Certificat medical verifie', $requete->fresh()->motif_requete);
        $view = (new \App\Http\Controllers\Admin\BiometrieHeureController())->manualCreate(new Request([
            'id_biometrie_import' => $requete->id, 'modifier_correction' => $correction->id,
        ]));
        $this->assertSame($correction->id, $view->getData()['correction']->id);
        $this->assertStringContainsString('id_heure_correction', $view->render());
        (new \App\Http\Controllers\Admin\BiometrieHeureController())->manualStore(new Request([
            'id_biometrie_import' => $requete->id, 'id_heure_correction' => $correction->id,
            'id_cours_enseignant' => 1, 'id_seance_cours' => 1, 'date_seance' => '2026-10-01',
            'type_requete' => 'absence_justifiee', 'observation' => 'Certificat medical confirme',
        ]));
        $this->assertStringContainsString('Certificat medical confirme', $correction->fresh()->observation);
        $this->import = $requete;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $requete);
        try { $controller->update(new Request(['motif_requete' => 'Changement interdit']), $requete); $this->fail('Dossier deja valide'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('motif_requete', $e->errors()); }
        try { $this->saisirHeures($requete, '14:00', 'lever'); $this->fail('Correction deja payee'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('import', $e->errors()); }
    }

    public function test_suppression_correction_retablit_la_seance_et_preserve_les_autres(): void
    {
        $reference = $this->import->heures_realisees()->first();
        $seconde = $reference->replicate();
        $seconde->id_seance_cours = 2;
        $seconde->date_seance = '2026-10-08';
        $seconde->save();
        $requete = $this->nouvelleRequete();
        foreach ([$reference, $seconde] as $h) {
            $copie = $h->replicate();
            $copie->fill(['id_biometrie_import' => $requete->id, 'type_requete' => 'absence_justifiee',
                'sanction_annulee' => true, 'sanction_avant_requete' => 6000]);
            $copie->save();
        }
        $controller = new \App\Http\Controllers\Admin\RequeteVacataireController();
        $premiereCorrection = $requete->heures_realisees()->where('id_seance_cours', 1)->firstOrFail();
        $controller->supprimerCorrection($requete, $premiereCorrection);
        $restauree = $premiereCorrection->fresh();
        $this->assertNull($restauree->type_requete);
        $this->assertFalse($restauree->sanction_annulee);
        $this->assertEquals($reference->montant_total, $restauree->montant_total);
        $this->assertSame(1, $requete->heures_realisees()->whereNotNull('type_requete')->count());
        $this->assertSame(2, $requete->fresh()->total_consolidees);
        $controller->supprimerCorrection($requete, $requete->heures_realisees()->whereNotNull('type_requete')->firstOrFail());
        $this->assertSame(0, $requete->heures_realisees()->count());
        $this->assertSame(0, $requete->fresh()->total_consolidees);
        $this->assertSame(2, $this->import->heures_realisees()->count());
    }

    public function test_suppression_correction_refuse_ordre_valide_et_dossier_regroupe(): void
    {
        $requete = $this->nouvelleRequete();
        $copie = $this->import->heures_realisees()->first()->replicate();
        $copie->fill(['id_biometrie_import' => $requete->id, 'type_requete' => 'absence_justifiee', 'sanction_annulee' => true]);
        $copie->save();
        $controller = new \App\Http\Controllers\Admin\RequeteVacataireController();
        $requete->update(['observations' => '[REGROUPE_DANS_IMPORT:99]']);
        try { $controller->supprimerCorrection($requete, $copie); $this->fail('Un dossier regroupe ne peut pas etre modifie.'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(422, $e->getStatusCode()); }
        $requete->update(['observations' => null]);
        $this->import = $requete;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $requete);
        try { $controller->supprimerCorrection($requete, $copie); $this->fail('Un ordre valide doit proteger la correction.'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('requete', $e->errors()); }
        $this->assertNotNull($copie->fresh());
    }

    public function test_claim_reference_shows_source_hours_and_single_biometric_punch_without_copying(): void
    {
        $this->preparerCoursManuel();
        $requete = $this->nouvelleRequete();
        \App\Models\BiometriePointage::create(['id_biometrie_import' => $this->import->id,
            'id_personnel' => $this->personnel->id, 'date_heure_pointage' => '2026-10-01 08:02:00']);
        $request = new Request(['id_cours_enseignant' => 1, 'id_seance_cours' => 1, 'date_seance' => '2026-10-01']);
        $json = (new \App\Http\Controllers\Admin\BiometrieHeureController())->referenceRequete($request, $requete)->getData(true);
        $this->assertEquals(6, $json['duree_realisee']);
        $this->assertEquals(6000, $json['sanction']);
        $this->assertTrue($json['historique_initial']['seance_trouvee']);
        $this->assertEquals(6000, $json['historique_initial']['sanction_seance']);
        $this->assertFalse($json['historique_initial']['ordre_initial']);
        $this->assertSame(['08:02'], $json['pointages']);
        $this->assertSame(0, $requete->heures_realisees()->count());
    }

    public function test_reference_displays_other_monthly_sanctions_without_attributing_them_to_missing_session(): void
    {
        $this->preparerCoursManuel();
        $this->import->heures_realisees()->update(['id_seance_cours' => 2]);
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $requete = $this->nouvelleRequete();
        $request = new Request(['id_cours_enseignant' => 1, 'id_seance_cours' => 1, 'date_seance' => '2026-10-01', 'presence_import' => 'absent']);
        $json = (new \App\Http\Controllers\Admin\BiometrieHeureController())->referenceRequete($request, $requete)->getData(true);
        $this->assertTrue($json['sans_consolidation']);
        $historique = $json['historique_initial'];
        $this->assertFalse($historique['seance_trouvee']);
        $this->assertNull($historique['sanction_seance']);
        $this->assertEquals(6000, $historique['sanction_mois_calculee']);
        $this->assertEquals(6000, $historique['sanction_archivee']);
        $this->assertCount(1, $historique['autres_sanctions']);
    }

    public function test_claim_requires_attested_hours_and_justification_for_presence(): void
    {
        $this->preparerCoursManuel();
        $requete = $this->nouvelleRequete();
        $base = ['id_biometrie_import' => $requete->id, 'id_cours_enseignant' => 1, 'id_seance_cours' => 1,
            'date_seance' => '2026-10-01', 'type_requete' => 'pointage_incomplet'];
        try {
            (new \App\Http\Controllers\Admin\BiometrieHeureController())->manualStore(new Request($base));
            $this->fail('Un pointage incomplet doit etre appuye par des horaires attestes et une justification');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('heure_debut_reelle', $e->errors());
            $this->assertArrayHasKey('observation', $e->errors());
        }
        $this->assertSame(0, $requete->heures_realisees()->count());
    }

    public function test_zero_initial_amount_keeps_corrective_tax_rate_across_entities(): void
    {
        $this->preparerCoursManuel();
        $this->import->heures_realisees()->update(['duree_realisee' => 4, 'montant_total' => 12000]);
        $this->ajouterHeure($this->personnel->id, 2);
        $requete = $this->nouvelleRequete();
        $this->saisirHeures($requete, '12:00', 'lever');
        $requete->heures_realisees()->update(['sanction_annulee' => true]);
        $this->import = $requete;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $requete);
        \App\Models\TauxImpot::query()->update(['taux' => 20]);
        $ligne = (new \App\Services\PaieImportVacataire())->lignes($requete)->firstWhere('id_entite', 2);
        $this->assertEquals(660, $ligne['impot']);
        $this->controller->store(Request::create('/', 'POST', $this->data(['id_entite' => 2])), $requete);
        $this->assertEquals(22680, \App\Models\LigneVirementVacataire::sum('net_a_payer'));
    }

    public function test_request_cannot_bypass_duplicate_payment_check_on_an_unrelated_import(): void
    {
        $this->preparerCoursManuel();
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $autre = $this->import->replicate();
        $autre->save();
        $heure = $this->import->heures_realisees()->first()->replicate();
        $heure->id_biometrie_import = $autre->id;
        $heure->save();
        $this->import = $autre;
        $requete = $this->nouvelleRequete();
        $this->saisirHeures($requete, '16:00');
        $this->import = $requete;
        try { $this->controller->store(Request::create('/', 'POST', $this->data()), $requete); $this->fail('Un autre import deja paye ne doit pas etre contourne'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('personnels', $e->errors()); }
        $this->assertSame(1, VirementVacataire::count());
    }

    public function test_reduction_in_rights_cannot_create_a_supplementary_payment(): void
    {
        $this->preparerCoursManuel();
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $requete = $this->nouvelleRequete();
        $this->saisirHeures($requete, '13:00');
        $ligne = (new \App\Services\PaieImportVacataire())->lignes($requete)->first();
        $this->assertLessThan(0, $ligne['net_avant_frais']);
        $this->assertTrue($ligne['reprise_a_verifier']);
        $this->import = $requete;
        try { $this->controller->store(Request::create('/', 'POST', $this->data()), $requete); $this->fail('Diminution de droits'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('personnels', $e->errors()); }
        $this->assertEquals(1, VirementVacataire::count());
    }

    private function ajouterHeure(int $personnel, int $entite): void
    {
        $h = HeureRealiseeEnseignant::first()->replicate();
        $h->id_personnel = $personnel;
        $h->id_entite = $entite;
        $h->id_seance_cours = HeureRealiseeEnseignant::count() + 1;
        $h->save();
    }

    public function test_bank_groups_are_independent_disjoint_and_support_exclusive_lists(): void
    {
        $autre = $this->ajouterEnseignant('Autre banque', 2, '002-123');
        $sansBanque = $this->ajouterEnseignant('Sans banque', null, '003-123');
        $sansCompte = $this->ajouterEnseignant('Sans compte', 1, '');
        $autreSansCompte = $this->ajouterEnseignant('Autre sans compte', 2, null);
        $cas = [
            [[], [$this->personnel->id]],
            [['inclure_banque' => 0, 'inclure_autres' => 1], [$autre->id]],
            [['inclure_banque' => 0, 'inclure_sans_banque' => 1], [$sansBanque->id, $sansCompte->id, $autreSansCompte->id]],
            [['inclure_autres' => 1], [$this->personnel->id, $autre->id]],
            [['inclure_banque' => 0], []],
            [['inclure_autres' => 1, 'inclure_sans_banque' => 1], [$this->personnel->id, $autre->id, $sansBanque->id, $sansCompte->id, $autreSansCompte->id]],
        ];
        foreach ($cas as [$options, $attendus]) {
            $view = $this->controller->create(new Request($options + ['id_entite' => 1, 'id_banque' => 1]), $this->import);
            $this->assertEqualsCanonicalizing($attendus, $view->getData()['lignes']->pluck('id_personnel')->all());
        }
        $this->controller->store(Request::create('/', 'POST', $this->data([
            'inclure_banque' => 0, 'inclure_sans_banque' => 1, 'personnels' => [$sansBanque->id],
        ])), $this->import);
        $this->assertEquals($sansBanque->id, VirementVacataire::first()->lignes->first()->id_personnel);
    }

    public function test_server_rejects_teacher_from_an_unselected_bank_group(): void
    {
        $sans = $this->ajouterEnseignant('Non affecte', null, '001-456');
        $autre = $this->ajouterEnseignant('Autre banque', 2, '002-456');
        foreach ([
            ['inclure_autres' => 1, 'personnels' => [$sans->id]],
            ['inclure_banque' => 0, 'inclure_sans_banque' => 1, 'personnels' => [$autre->id]],
            ['inclure_banque' => 0, 'inclure_sans_banque' => 1],
        ] as $options) {
            try {
                $this->controller->store(Request::create('/', 'POST', $this->data($options)), $this->import);
                $this->fail('Le groupe non selectionne doit etre refuse.');
            } catch (ValidationException $exception) { $this->assertArrayHasKey('personnels', $exception->errors()); }
        }
        $this->assertEquals(0, VirementVacataire::count());
    }

    public function test_unpaid_request_can_be_deleted_without_touching_initial_import_or_other_requests(): void
    {
        $this->preparerCoursManuel();
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $parent = $this->import;
        $requete = $this->nouvelleRequete();
        $this->saisirHeures($requete, '16:00');
        $autre = $this->nouvelleRequete();
        $controller = new \App\Http\Controllers\Admin\BiometrieHeureController();
        $html = $controller->manualCreate(new Request(['id_biometrie_import' => $requete->id]))->render();
        $this->assertStringContainsString('Supprimer le dossier', $html);
        $this->assertStringContainsString(route('biometrie_heures.destroy', $requete), $html);
        $response = $controller->destroy($requete);
        $this->assertSame(route('biometrie_heures.manual.create'), $response->getTargetUrl());
        $this->assertNull(BiometrieImport::find($requete->id));
        $this->assertSame(0, HeureRealiseeEnseignant::where('id_biometrie_import', $requete->id)->count());
        $this->assertNotNull($parent->fresh());
        $this->assertNotNull($autre->fresh());
        $this->assertEquals(6, $parent->heures_realisees()->first()->duree_realisee);
        $this->assertSame(1, VirementVacataire::count());
    }

    public function test_request_with_validated_order_cannot_be_deleted(): void
    {
        $this->preparerCoursManuel();
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $requete = $this->nouvelleRequete();
        $this->saisirHeures($requete, '16:00');
        $this->import = $requete;
        $this->controller->store(Request::create('/', 'POST', $this->data()), $requete);
        try {
            (new \App\Http\Controllers\Admin\BiometrieHeureController())->destroy($requete);
            $this->fail('Un dossier avec ordre valide doit etre conserve.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('import', $exception->errors());
        }
        try {
            (new \App\Http\Controllers\Admin\BiometrieHeureController())->clearConsolidation($requete);
            $this->fail('Les heures servant au paiement valide doivent etre conservees.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('import', $exception->errors());
        }
        $this->assertNotNull($requete->fresh());
        $this->assertSame(1, $requete->heures_realisees()->count());
        $this->assertSame(2, VirementVacataire::count());
    }

    public function test_several_orders_exhaust_an_entity_without_repeating_teacher(): void
    {
        $deuxieme = $this->ajouterEnseignant('Deuxieme enseignant', 1, '002-456');
        $troisieme = $this->ajouterEnseignant('Troisieme enseignant', 1, '003-456');
        $this->ajouterHeure($this->personnel->id, 2);
        $filtre = new Request(['id_entite' => 1, 'id_banque' => 1]);
        $ancienFormulaire = $this->data();
        $this->controller->store(Request::create('/', 'POST', $this->data(['personnels' => [$deuxieme->id]])), $this->import);
        $vue = $this->controller->create($filtre, $this->import)->getData();
        $this->assertContains($this->personnel->id, $vue['lignes']->pluck('id_personnel')->all());
        $this->assertNotContains($deuxieme->id, $vue['lignes']->pluck('id_personnel')->all());
        $this->controller->store(Request::create('/', 'POST', $this->data()), $this->import);
        $vue = $this->controller->create($filtre, $this->import)->getData();
        $this->assertSame([$troisieme->id], $vue['lignes']->pluck('id_personnel')->all());
        $this->assertSame(['total' => 3, 'valides' => 2, 'restants' => 1], $vue['suivi']);
        try {
            $this->controller->store(Request::create('/', 'POST', $ancienFormulaire), $this->import);
            $this->fail('Une ancienne page ne doit pas permettre de payer deux fois.');
        } catch (ValidationException $exception) { $this->assertArrayHasKey('personnels', $exception->errors()); }
        $this->controller->store(Request::create('/', 'POST', $this->data(['personnels' => [$troisieme->id]])), $this->import);
        $vue = $this->controller->create($filtre, $this->import)->getData();
        $this->assertCount(0, $vue['lignes']);
        $this->assertSame(0, $vue['suivi']['restants']);
        $this->assertEquals(3, VirementVacataire::count());
        $autreEntite = $this->controller->create(new Request(['id_entite' => 2, 'id_banque' => 1]), $this->import)->getData();
        $this->assertSame([$this->personnel->id], $autreEntite['lignes']->pluck('id_personnel')->all());
        $this->controller->store(Request::create('/', 'POST', $this->data(['id_entite' => 2])), $this->import);
        $this->assertEquals(4, VirementVacataire::count());
    }
}

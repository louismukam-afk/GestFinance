<?php

namespace Tests\Unit;

use App\Models\CoursEnseignant;
use App\Models\DisciplinePersonnel;
use App\Models\HeureRealiseeEnseignant;
use App\Models\personnel;
use App\Models\ProgrammeSpecialite;
use App\Models\specialite;
use App\Services\RapportImportBiometrie;
use Tests\TestCase;

class RapportImportBiometrieTest extends TestCase
{
    private function heure(float $prevu, float $realise): HeureRealiseeEnseignant
    {
        $heure = new HeureRealiseeEnseignant([
            'id_personnel' => 1, 'id_specialite' => 2, 'id_seance_cours' => 3, 'date_seance' => '2026-10-15',
            'heure_debut_prevue' => '08:00:00', 'heure_fin_prevue' => '10:00:00',
            'duree_prevue' => $prevu, 'duree_realisee' => $realise, 'montant_taux' => 3000, 'montant_total' => $realise * 3000,
        ]);
        $heure->setRelation('personnel', new personnel(['nom' => 'Enseignant test']));
        $programme = new ProgrammeSpecialite();
        $programme->setRelation('specialite', new specialite(['nom_specialite' => 'Informatique']));
        $programme->setRelation('matiere', null);
        $cours = new CoursEnseignant();
        $cours->setRelation('programme', $programme);
        $heure->setRelation('cours', $cours);

        return $heure;
    }

    public function test_financial_report_reconciles_budget_cuts_sanctions_and_net(): void
    {
        $service = new RapportImportBiometrie();
        foreach ([[8, 6, 12000], [4, 1, 0]] as [$prevu, $realise, $net]) {
            $ligne = $service->finances(collect([$this->heure($prevu, $realise)]))->first();
            $this->assertEquals($net, $ligne['montant_total']);
            $this->assertEquals($ligne['montant_prevu'], $ligne['coupe_heures'] + $ligne['sanction_retenue'] + $ligne['montant_total']);
            $this->assertEquals($ligne['montant_sanction'], $ligne['sanction_retenue'] + $ligne['sanction_non_imputable']);
        }
    }

    public function test_absence_without_monthly_earnings_shows_calculated_but_unapplied_sanction(): void
    {
        $ligne = (new RapportImportBiometrie())->finances(collect([$this->heure(2, 0)]))->first();
        $this->assertEquals(6000, $ligne['montant_sanction']);
        $this->assertEquals(0, $ligne['sanction_retenue']);
        $this->assertEquals(6000, $ligne['sanction_non_imputable']);
    }

    public function test_discipline_report_groups_by_specialty_and_teacher_and_preserves_justification(): void
    {
        $discipline = new DisciplinePersonnel([
            'id_personnel' => 1, 'id_seance_cours' => 3, 'date_discipline' => '2026-10-15', 'statut' => 'justifie',
        ]);
        $groupes = (new RapportImportBiometrie())->discipline(collect([$this->heure(2, 0)]), collect([$discipline]));
        $this->assertSame('Informatique', $groupes[0]['specialite']);
        $enseignant = $groupes[0]['enseignants'][0];
        $this->assertSame('Enseignant test', $enseignant['enseignant']);
        $this->assertSame('2026-10', $enseignant['mois']);
        $evenement = $enseignant['evenements'][0];
        $this->assertSame('15/10/2026', $evenement['date']);
        $this->assertSame('justifie', $evenement['statuts']);
        $this->assertEquals(2, $evenement['manquantes']);
    }

    public function test_request_report_lists_corrected_slots_even_when_no_anomaly_remains(): void
    {
        $levee = $this->heure(2, 0);
        $levee->fill(['type_requete' => 'absence_justifiee', 'sanction_annulee' => true,
            'duree_avant_requete' => 0, 'montant_avant_requete' => 0, 'sanction_avant_requete' => 6000]);
        $presence = $this->heure(2, 2);
        $presence->fill(['type_requete' => 'presence_manuelle', 'sanction_annulee' => true,
            'duree_avant_requete' => 0, 'montant_avant_requete' => 0, 'sanction_avant_requete' => 0]);
        $nonModifiee = $this->heure(2, 2);
        $rapport = (new RapportImportBiometrie())->correctionsRequete(collect([$levee, $presence, $nonModifiee]));

        $this->assertCount(2, $rapport[0]['corrections']);
        $this->assertSame('08:00 - 10:00', $rapport[0]['corrections'][0]['plage']);
        $this->assertEquals(6000, $rapport[0]['corrections'][0]['sanction_levee']);
        $this->assertEquals(0, $rapport[0]['corrections'][0]['heures_montant']);
        $this->assertEquals(6000, $rapport[0]['corrections'][1]['heures_montant']);
        $this->assertEquals(0, $rapport[0]['corrections'][1]['sanction_levee']);
    }

    public function test_request_financial_table_contains_only_corrected_courses(): void
    {
        $corrigee = $this->heure(2, 2);
        $corrigee->fill(['id_cours_enseignant' => 10, 'type_requete' => 'presence_manuelle',
            'duree_avant_requete' => 0, 'montant_avant_requete' => 0, 'sanction_avant_requete' => 6000]);
        $autreCours = $this->heure(3, 2);
        $autreCours->fill(['id_cours_enseignant' => 11]);
        $autreEnseignant = $this->heure(2, 2);
        $autreEnseignant->fill(['id_personnel' => 2, 'id_cours_enseignant' => 12]);
        $service = new RapportImportBiometrie();
        $lignes = $service->financesRequete(collect([$corrigee, $autreCours, $autreEnseignant]));
        $this->assertCount(1, $lignes);
        $this->assertEquals(10, $lignes[0]['id_cours']);
        $this->assertSame('15/10/2026', $lignes[0]['date_seance']);
        $this->assertEquals(6000, $lignes[0]['montant_brut']);
        $correction = $service->correctionsRequete(collect([$corrigee]))[0]['corrections'][0];
        $this->assertEquals(6000, $correction['sanction_levee']);
        $this->assertEquals(6000, $correction['heures_montant']);
        $import = new \App\Models\BiometrieImport(['type_import' => 'requete', 'date_debut' => '2026-10-01', 'date_fin' => '2026-10-31']);
        $import->id = 28;
        $html = view('Admin.EmploiTemps.biometrie.rapport_import', [
            'title' => 'Rapport financier', 'rapport' => 'financier', 'import' => $import,
            'finances' => $lignes, 'corrections' => $service->correctionsRequete(collect([$corrigee])),
            'bulletins' => collect(), 'groupes' => collect(), 'restitutions' => $service->restitutionSanctions(collect([$corrigee])),
        ])->render();
        $this->assertStringContainsString('Budget prevu', $html);
        $this->assertStringContainsString('Sanction levee calculee', $html);
        $this->assertStringContainsString('Heures reintegrees en brut', $html);
        $this->assertStringContainsString('(#10)', $html);
        $this->assertStringContainsString('Date de seance', $html);
        $this->assertStringContainsString('15/10/2026', $html);
        $this->assertStringNotContainsString('(#11)', $html);
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->setPaper('a4', 'landscape')->output();
        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    public function test_request_scope_keeps_all_monthly_sessions_only_for_corrected_teachers(): void
    {
        $correction = $this->heure(2, 1);
        $correction->type_requete = 'retard_regularise';
        $autreSeance = $this->heure(2, 2);
        $autreEnseignant = $this->heure(2, 2);
        $autreEnseignant->id_personnel = 2;
        $service = new RapportImportBiometrie();
        $resultat = $service->heuresEnseignantsCorriges(collect([$correction, $autreSeance, $autreEnseignant]));
        $this->assertCount(2, $resultat);
        $this->assertSame([1, 1], $resultat->pluck('id_personnel')->all());
        $this->assertCount(1, $service->financesRequete($resultat));
    }

    public function test_regularisation_report_selects_retard_with_positive_sanction_and_keeps_monthly_context(): void
    {
        $import = new \App\Models\BiometrieImport(['type_import' => 'requete', 'observations' => '[REGULARISATION_DROIT_INTEGRAL]']);
        $retard = $this->heure(2, 1);
        $retard->fill(['type_requete' => 'retard_regularise', 'sanction_avant_requete' => 3000,
            'sanction_annulee' => true, 'observation' => 'Regularisation collective du retard.']);
        $absence = $this->heure(2, 0);
        $absence->fill(['type_requete' => 'absence_justifiee', 'sanction_avant_requete' => 6000, 'sanction_annulee' => true]);
        $zero = $this->heure(2, 2);
        $zero->fill(['id_personnel' => 2, 'type_requete' => 'retard_regularise', 'sanction_avant_requete' => 0,
            'sanction_annulee' => true, 'observation' => 'Regularisation collective du retard.']);
        $service = new RapportImportBiometrie();
        $resultat = $service->heuresPourRapport(collect([$retard, $absence, $zero]), $import);
        $this->assertCount(2, $resultat);
        $this->assertCount(1, $resultat->whereNotNull('type_requete'));
        $this->assertNull($resultat[1]->type_requete);
        $this->assertSame('absence_justifiee', $absence->type_requete);
        $this->assertCount(1, $service->financesRequete($resultat));
    }

    public function test_request_financial_table_separates_dates_of_the_same_course(): void
    {
        $premiere = $this->heure(2, 2);
        $premiere->fill(['id_cours_enseignant' => 10, 'type_requete' => 'presence_manuelle']);
        $seconde = $this->heure(2, 2);
        $seconde->fill(['id_cours_enseignant' => 10, 'type_requete' => 'presence_manuelle', 'date_seance' => '2026-10-22']);
        $lignes = (new RapportImportBiometrie())->financesRequete(collect([$premiere, $seconde]));
        $this->assertCount(2, $lignes);
        $this->assertSame(['15/10/2026', '22/10/2026'], $lignes->pluck('date_seance')->all());
    }

    public function test_regularisation_affiche_les_seances_de_reference_de_la_meme_entite(): void
    {
        $correction = $this->heure(6, 5.38);
        $correction->fill(['id_entite' => 1, 'id_cours_enseignant' => 10, 'date_seance' => '2026-10-13', 'type_requete' => 'absence_justifiee']);
        $reference = $this->heure(4, 4);
        $reference->fill(['id_entite' => 1, 'id_cours_enseignant' => 10, 'date_seance' => '2026-10-15', 'montant_taux' => 2000, 'montant_total' => 8000]);
        $autreEntite = $this->heure(4, 4);
        $autreEntite->id_entite = 2;
        $autreEnseignant = $this->heure(4, 4);
        $autreEnseignant->fill(['id_entite' => 1, 'id_personnel' => 2]);
        $service = new RapportImportBiometrie();
        $heures = collect([$correction, $reference, $autreEntite, $autreEnseignant]);
        $lignes = $service->financesRequete($heures, true);
        $this->assertCount(2, $lignes);
        $this->assertSame(['Correction', 'Séance de référence'], $lignes->pluck('nature_plage')->all());
        $this->assertSame('15/10/2026', $lignes[1]['date_seance']);
        $this->assertEquals(8000, $lignes[1]['montant_brut']);
    }

    public function test_request_restitution_total_excludes_other_monthly_earnings_and_confirmed_hours(): void
    {
        $travail = $this->heure(8, 8);
        $corrigee = $this->heure(4, 4);
        $corrigee->fill(['type_requete' => 'presence_manuelle', 'duree_avant_requete' => 0,
            'montant_avant_requete' => 0, 'sanction_avant_requete' => 12000]);
        $ligne = (new RapportImportBiometrie())->restitutionSanctions(collect([$travail, $corrigee]))->first();
        $this->assertEquals(12000, $ligne['restitution']);
        $this->assertEquals(12000, $ligne['heures']);
        $this->assertNotEquals(36000, $ligne['restitution']);
        $sansBrut = (new RapportImportBiometrie())->restitutionSanctions(collect([$corrigee]))->first();
        $this->assertEquals(0, $sansBrut['restitution']);
        $this->assertEquals(12000, $sansBrut['heures']);
    }
}

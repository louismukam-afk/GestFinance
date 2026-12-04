<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Tests\TestCase;

class RapportPaiePeriodePresentationTest extends TestCase
{
    public function test_les_montants_des_ordres_et_le_detail_sont_groupes_par_entite(): void
    {
        $ligne = fn($id, $nom, $impot, $frais) => [
            'entite_id' => $id, 'entite' => $nom, 'cycle_id' => 1, 'cycle' => 'Cycle',
            'filiere_id' => 1, 'filiere' => 'Filière', 'niveau_id' => 1, 'niveau' => 'Niveau',
            'specialite_id' => 1, 'specialite' => 'Spécialité', 'ordre' => $id, 'import' => $id,
            'nature' => 'initial', 'parent' => null, 'banque' => 'Banque', 'enseignants' => 1,
            'brut' => 1000, 'sanction_retenue' => 0, 'impot' => $impot, 'frais' => $frais, 'net' => 1000 - $impot - $frais,
        ];
        $html = view('Admin.EmploiTemps.rapport_paie_periode.table', [
            'debut' => Carbon::parse('2026-09-28'), 'fin' => Carbon::parse('2026-10-31'),
            'emplois' => collect(), 'consolidations' => collect(), 'sansOrdre' => collect(),
            'requetesSansOrdre' => collect(), 'partiels' => collect(),
            'banque' => collect([$ligne(1, 'Entité Alpha', 100, 10), $ligne(2, 'Entité Beta', 200, 20)]),
        ])->render();

        $alpha = strpos($html, 'Entité : Entité Alpha');
        $beta = strpos($html, 'Entité : Entité Beta');
        $this->assertNotFalse($alpha);
        $this->assertNotFalse($beta);
        $this->assertLessThan($beta, $alpha);
        $this->assertStringContainsString('100,00', substr($html, $alpha, $beta - $alpha));
        $this->assertStringNotContainsString('200,00', substr($html, $alpha, $beta - $alpha));
        $this->assertStringContainsString('200,00', substr($html, $beta));
        $this->assertStringContainsString('300,00', substr($html, 0, $alpha));
        $this->assertStringContainsString('30,00', substr($html, 0, $alpha));
    }
}

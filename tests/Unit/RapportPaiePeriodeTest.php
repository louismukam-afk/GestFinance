<?php

namespace Tests\Unit;

use App\Models\{BiometrieImport, HeureRealiseeEnseignant, LigneVirementVacataire, VirementVacataire};
use App\Services\RapportPaiePeriode;
use Tests\TestCase;

class RapportPaiePeriodeTest extends TestCase
{
    public function test_les_requetes_ordonnees_remplacent_la_version_initiale_sans_inclure_les_autres(): void
    {
        $heure = function ($import, $parent, $personnel, $montant) {
            $h = new HeureRealiseeEnseignant(['id_biometrie_import' => $import, 'id_personnel' => $personnel,
                'id_entite' => 1, 'date_seance' => '2026-10-26', 'montant_total' => $montant]);
            $source = new BiometrieImport();
            $source->id_import_parent = $parent;
            $h->setRelation('import', $source);
            return $h;
        };
        $ligne = function ($id, $import, $parent, $personnel, $valide = true) {
            $ordre = new VirementVacataire(['id_biometrie_import' => $import, 'id_import_parent' => $parent,
                'date_debut' => '2026-10-01', 'date_fin' => '2026-10-31',
                'mois_requete' => $parent ? '2026-10-01' : null, 'valide_at' => $valide ? '2026-11-01' : null]);
            $ordre->id = $id;
            $ligne = new LigneVirementVacataire(['id_biometrie_import' => $import, 'id_personnel' => $personnel, 'id_entite' => 1]);
            $ligne->setRelation('virement', $ordre);
            return $ligne;
        };
        $heures = collect([$heure(10, null, 1, 6000), $heure(53, 10, 1, 5000),
            $heure(10, null, 2, 7000), $heure(53, 10, 3, 4000), $heure(54, 10, 1, 8000),
            $heure(11, null, 1, 3000), $heure(12, null, 1, 2000), $heure(10, null, 3, 9000)]);
        $lignes = collect([$ligne(1, 10, null, 1), $ligne(2, 53, 10, 1),
            $ligne(3, 53, 10, 3), $ligne(4, 54, 10, 1, false), $ligne(5, 11, null, 1)]);

        $service = new RapportPaiePeriode();
        $retenues = $service->heuresAvecOrdre($heures, $lignes);
        self::assertSame([5000.0, 4000.0, 3000.0], $retenues->pluck('montant_total')->all());
        self::assertSame([1, 3, 1], $retenues->pluck('id_personnel')->all());
        self::assertSame([7000.0, 2000.0], $service->heuresSansOrdre($heures, $lignes, false)->pluck('montant_total')->all());
        self::assertSame([8000.0], $service->heuresSansOrdre($heures, $lignes, true)->pluck('montant_total')->all());
    }
}

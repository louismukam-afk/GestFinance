<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use App\Models\BiometrieImport;
use App\Models\HeureRealiseeEnseignant;

class RapportImportBiometrie
{
    public function heuresPourRapport(Collection $heures, ?BiometrieImport $import): Collection
    {
        if (!$import?->estRequete()) { return $heures; }
        if (!str_contains((string) $import->observations, '[REGULARISATION_DROIT_INTEGRAL]')) {
            return $this->heuresEnseignantsCorriges($heures);
        }

        $cle = fn($h) => implode('|', [$h->id_personnel, $h->id_entite, $h->id_seance_cours,
            $h->date_seance->format('Y-m-d'), $h->heure_debut_prevue]);
        $reprises = collect();
        $sourcesConnues = collect();
        if ($import->exists) {
            $sourcesConnues = HeureRealiseeEnseignant::whereNotNull('type_requete')
                ->whereHas('import', fn($q) => $q->where('id_import_parent', $import->id_import_parent)
                    ->whereDate('mois_requete', $import->mois_requete)
                    ->where('observations', 'like', '%[REGROUPE_DANS_IMPORT:'.$import->id.']%'))
                ->get()->mapWithKeys(fn($h) => [$cle($h) => true]);
            $reprises = HeureRealiseeEnseignant::whereNotNull('type_requete')
                ->whereHas('import', fn($q) => $q->where('id_import_parent', $import->id_import_parent)
                    ->whereDate('mois_requete', $import->mois_requete)
                    ->where('observations', 'like', '%[REGROUPE_DANS_IMPORT:'.$import->id.']%'))
                ->whereNotExists(fn($q) => $q->selectRaw('1')->from('lignes_virement_vacataires as lv')
                    ->whereColumn('lv.id_biometrie_import', 'heures_realisees_enseignants.id_biometrie_import')
                    ->whereColumn('lv.id_personnel', 'heures_realisees_enseignants.id_personnel')
                    ->whereColumn('lv.id_entite', 'heures_realisees_enseignants.id_entite'))
                ->get()->mapWithKeys(fn($h) => [$cle($h) => true]);
        }
        $estRetardSanctionne = fn($h) => $h->type_requete !== null
            && str_contains((string) $h->observation, 'Regularisation collective du retard.')
            && $h->sanction_avant_requete !== null
            && $h->sanction_avant_requete > ($h->sanction_annulee ? 0 : max($h->duree_prevue - $h->duree_realisee, 0) * $h->montant_taux);
        // Une copie peut subsister après suppression de son dossier source : son origine n'est alors plus vérifiable.
        $origineManquante = fn($h) => $import->exists && $h->type_requete !== null
            && str_starts_with((string) $h->observation, 'R ') && !$sourcesConnues->has($cle($h));
        $estCorrectionAffichee = fn($h) => $estRetardSanctionne($h)
            || ($h->type_requete !== null && $reprises->has($cle($h))) || $origineManquante($h);
        $personnels = $heures->filter($estCorrectionAffichee)->pluck('id_personnel')->unique();

        return $heures->whereIn('id_personnel', $personnels)->map(function ($heure) use ($estCorrectionAffichee, $origineManquante) {
            if ($estCorrectionAffichee($heure) || $heure->type_requete === null) {
                if ($origineManquante($heure)) { $heure->setAttribute('rapport_origine_a_verifier', true); }
                return $heure;
            }
            $copie = clone $heure;
            $copie->type_requete = null;
            return $copie;
        })->values();
    }

    /** Conserve toutes les séances mensuelles des seuls enseignants corrigés. */
    public function heuresEnseignantsCorriges(Collection $heures): Collection
    {
        $personnels = $heures->whereNotNull('type_requete')->pluck('id_personnel')->unique();

        return $heures->whereIn('id_personnel', $personnels)->values();
    }

    public function restitutionSanctions(Collection $heures): Collection
    {
        $personnels = $heures->whereNotNull('type_requete')->pluck('id_personnel')->unique();
        return $heures->whereIn('id_personnel', $personnels)
            ->groupBy(fn($h) => $h->id_personnel.'|'.$h->date_seance->format('Y-m'))
            ->map(function ($items) {
                $corrections = $items->whereNotNull('type_requete');
                if ($corrections->isEmpty()) { return null; }
                $incomplet = $corrections->contains(fn($h) => $h->montant_avant_requete === null || $h->sanction_avant_requete === null);
                if ($incomplet) {
                    return ['id_personnel' => $items->first()->id_personnel, 'enseignant' => $items->first()->personnel->nom ?? '-',
                        'mois' => $items->first()->date_seance->format('Y-m'), 'restitution' => null, 'heures' => null];
                }
                $brutAvant = $items->sum(fn($h) => $h->type_requete !== null ? $h->montant_avant_requete : $h->montant_total);
                $sanctionAvant = $items->sum(fn($h) => $h->type_requete !== null ? $h->sanction_avant_requete : ($h->sanction_annulee ? 0 : max($h->duree_prevue - $h->duree_realisee, 0) * $h->montant_taux));
                $brutApres = $items->sum('montant_total');
                $sanctionApres = $items->sum(fn($h) => $h->sanction_annulee ? 0 : max($h->duree_prevue - $h->duree_realisee, 0) * $h->montant_taux);
                return ['id_personnel' => $items->first()->id_personnel, 'enseignant' => $items->first()->personnel->nom ?? '-',
                    'mois' => $items->first()->date_seance->format('Y-m'),
                    'restitution' => round(min($sanctionAvant, $brutAvant) - min($sanctionApres, $brutApres), 2),
                    'heures' => round($corrections->sum(fn($h) => $h->montant_total - $h->montant_avant_requete), 2)];
            })->filter()->values();
    }

    public function financesRequete(Collection $heures, bool $avecContexte = false): Collection
    {
        $selection = $avecContexte ? $this->heuresContexteRequete($heures) : $heures->whereNotNull('type_requete');
        return $selection
            ->groupBy(fn($h) => $h->id_personnel.'|'.$h->id_entite.'|'.$h->id_cours_enseignant.'|'.$h->date_seance->format('Y-m-d').'|'.($h->type_requete === null ? 'reference' : 'correction'))
            ->map(function ($items) {
                $ligne = $this->finances($items)->first();
                $ligne['matiere'] = $items->first()->cours?->programme?->matiere?->nom_matiere ?? '-';
                $ligne['id_cours'] = $items->first()->id_cours_enseignant;
                $ligne['nature_plage'] = $items->first()->type_requete === null ? 'Séance de référence' : ($items->contains(fn($h) => $h->rapport_origine_a_verifier) ? 'Correction — origine à vérifier' : 'Correction');
                $ligne['date_seance'] = $items->first()->date_seance->format('d/m/Y');
                return $ligne;
            })->values();
    }

    /** Les séances de référence expliquent le droit mensuel, sans présumer qu'elles restent dues. */
    public function heuresContexteRequete(Collection $heures): Collection
    {
        $cles = $heures->whereNotNull('type_requete')->mapWithKeys(fn($h) => [$h->id_personnel.'|'.$h->id_entite.'|'.$h->date_seance->format('Y-m') => true]);
        return $heures->filter(fn($h) => $cles->has($h->id_personnel.'|'.$h->id_entite.'|'.$h->date_seance->format('Y-m')))->values();
    }

    public function correctionsRequete(Collection $heures): Collection
    {
        return $heures->whereNotNull('type_requete')->groupBy('id_personnel')->map(function ($items) {
            return [
                'id_personnel' => $items->first()->id_personnel,
                'enseignant' => $items->first()->personnel->nom ?? '-',
                'corrections' => $items->sortBy('date_seance')->map(function ($heure) {
                    $sanctionApres = $heure->sanction_annulee ? 0 : round(max($heure->duree_prevue - $heure->duree_realisee, 0) * $heure->montant_taux, 2);
                    $sanctionAvant = $heure->sanction_avant_requete;
                    $montantAvant = $heure->montant_avant_requete;
                    return [
                        'date' => $heure->date_seance->format('d/m/Y'),
                        'matiere' => $heure->cours?->programme?->matiere?->nom_matiere ?? '-',
                        'plage' => substr($heure->heure_debut_prevue, 0, 5).' - '.substr($heure->heure_fin_prevue, 0, 5),
                        'type' => $heure->libelle_type_requete ?? $heure->type_requete,
                        'sanction_avant' => $sanctionAvant,
                        'sanction_apres' => $sanctionApres,
                        'sanction_levee' => $sanctionAvant === null ? null : round($sanctionAvant - $sanctionApres, 2),
                        'heures_avant' => $heure->duree_avant_requete,
                        'heures_apres' => $heure->duree_realisee,
                        'heures_montant' => $montantAvant === null ? null : round($heure->montant_total - $montantAvant, 2),
                        'observation' => $heure->observation,
                    ];
                })->values(),
            ];
        })->values();
    }

    public function finances(Collection $heures): Collection
    {
        return $heures->groupBy(fn($heure) => $heure->id_personnel.'|'.$heure->date_seance->format('Y-m'))
            ->map(function ($items) {
                $total = (new DecompteHeuresEnseignant())->totaux($items)->first();
                $prevu = round($items->sum(fn($heure) => $heure->duree_prevue * $heure->montant_taux), 2);
                $retenue = min($total['montant_sanction'], $total['montant_brut']);

                return array_merge($total, [
                    'montant_prevu' => $prevu,
                    'coupe_heures' => max(round($prevu - $total['montant_brut'], 2), 0),
                    'sanction_retenue' => $retenue,
                    'sanction_non_imputable' => max(round($total['montant_sanction'] - $retenue, 2), 0),
                    'impact_total' => round($prevu - $total['montant_total'], 2),
                ]);
            })->values();
    }

    public function discipline(Collection $heures, Collection $disciplines): Collection
    {
        $disciplines = $disciplines->groupBy(fn($discipline) => implode('|', [
            $discipline->id_personnel, $discipline->id_seance_cours, $discipline->date_discipline->format('Y-m-d'),
        ]));

        return $heures->groupBy('id_specialite')->map(function ($items) use ($disciplines) {
            return [
                'specialite' => $items->first()->cours?->programme?->specialite?->nom_specialite ?? 'Specialite non renseignee',
                'enseignants' => $items->groupBy(fn($heure) => $heure->id_personnel.'|'.$heure->date_seance->format('Y-m'))
                    ->map(function ($seances) use ($disciplines) {
                        $total = (new DecompteHeuresEnseignant())->totaux($seances)->first();
                        $evenements = collect();
                        foreach ($seances->sortBy('date_seance') as $heure) {
                            $manquantes = max(round($heure->duree_prevue - $heure->duree_realisee, 2), 0);
                            $retard = $heure->heure_debut_reelle
                                ? max(Carbon::parse($heure->heure_debut_prevue)->diffInMinutes(Carbon::parse($heure->heure_debut_reelle), false), 0) : 0;
                            if ($manquantes <= 0 && $retard <= 0) {
                                continue;
                            }
                            $constats = $disciplines->get(implode('|', [$heure->id_personnel, $heure->id_seance_cours, $heure->date_seance->format('Y-m-d')]), collect());
                            $nature = $heure->duree_realisee <= 0 ? 'Absence ou presence non etablie' : 'Presence partielle';
                            if ($retard > 0) {
                                $nature .= ' / retard '.$retard.' min';
                            }
                            $evenements->push([
                                'date' => $heure->date_seance->format('d/m/Y'),
                                'matiere' => $heure->cours?->programme?->matiere?->nom_matiere ?? '-',
                                'plage' => substr($heure->heure_debut_prevue, 0, 5).' - '.substr($heure->heure_fin_prevue, 0, 5),
                                'nature' => $nature,
                                'manquantes' => $manquantes,
                                'statuts' => $constats->pluck('statut')->unique()->implode(', ') ?: 'A verifier',
                                'observation' => $heure->observation,
                            ]);
                        }

                        return array_merge($total, ['evenements' => $evenements]);
                    })->values(),
            ];
        })->values();
    }
}

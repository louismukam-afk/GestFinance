<?php

namespace App\Services;

use App\Models\{BiometrieImport, CoursEnseignant, HeureRealiseeEnseignant, LigneVirementVacataire, TauxHoraire, VirementVacataire};
use Carbon\Carbon;
use Illuminate\Support\Collection;

class RapportPaiePeriode
{
    public function calculer(Carbon $debut, Carbon $fin): array
    {
        $cours = CoursEnseignant::with(['programme.specialite', 'programme.entite', 'seances.plage', 'taux_horaire'])
            ->whereDate('date_debut', '<=', $fin)->whereDate('date_fin', '>=', $debut)->get();
        $taux = TauxHoraire::where('statut', 'actif')->where('par_defaut', true)->first()
            ?: TauxHoraire::where('statut', 'actif')->orderByDesc('id')->first();
        $emplois = $this->emplois($cours, $debut, $fin, $taux?->montant);

        $ordres = VirementVacataire::whereNotNull('valide_at')->whereDate('date_debut', '<=', $fin)
            ->whereDate('date_fin', '>=', $debut)->orderBy('id')->get();
        $toutesLignes = LigneVirementVacataire::whereIn('id_virement', $ordres->pluck('id'))->with('virement')->get();
        $heures = HeureRealiseeEnseignant::with(['import', 'cours.programme.specialite', 'cours.programme.entite'])
            ->whereBetween('date_seance', [$debut->toDateString(), $fin->toDateString()])
            ->whereHas('import', fn($q) => $q->pourEnseignants())->get();
        $consolidations = $this->consolidations($this->heuresAvecOrdre($heures, $toutesLignes));
        $sansOrdre = $this->consolidations($this->heuresSansOrdre($heures, $toutesLignes, false));
        $requetesSansOrdre = $this->consolidations($this->heuresSansOrdre($heures, $toutesLignes, true));

        $complets = $ordres->filter(fn($o) => $o->date_debut->gte($debut) && $o->date_fin->lte($fin));
        $partiels = $ordres->diff($complets)->values();
        $lignes = $toutesLignes->whereIn('id_virement', $complets->pluck('id'));
        // Les archives ne contiennent pas de ventilation par spécialité. Une affectation n'est exacte
        // que si toutes les séances archivées pour cette ligne appartiennent à une même spécialité.
        $sources = HeureRealiseeEnseignant::whereIn('id_biometrie_import', $complets->pluck('id_biometrie_import'))
            ->get(['id_biometrie_import', 'id_personnel', 'id_entite', 'id_cycle', 'id_filiere', 'id_niveau', 'id_specialite', 'date_seance'])
            ->groupBy(fn($h) => $h->id_biometrie_import.'|'.$h->id_personnel.'|'.$h->id_entite);
        $banque = $lignes->groupBy(function ($ligne) use ($sources) {
            $key = $ligne->id_biometrie_import.'|'.$ligne->id_personnel.'|'.$ligne->id_entite;
            $items = $sources->get($key, collect());
            $dimensions = $items->map(fn($h) => implode('|', [$h->id_cycle, $h->id_filiere, $h->id_niveau, $h->id_specialite]))->unique();
            $ids = $items->first();
            $complet = $ids && $ids->id_cycle && $ids->id_filiere && $ids->id_niveau && $ids->id_specialite;
            return $ligne->id_virement.'|'.($complet && $dimensions->count() === 1 ? $dimensions->first() : '0|0|0|0');
        })->map(function ($items, $key) {
            [$idOrdre, $cycle, $filiere, $niveau, $specialite] = array_map('intval', explode('|', $key));
            $ordre = $items->first()->virement;
            $details = $items->flatMap(fn($ligne) => $ligne->details ?? []);
            $sanctionIncomplete = $details->isEmpty() || $details->contains(fn($detail) => !array_key_exists('sanction_retenue', $detail));
            return ['ordre' => $idOrdre, 'import' => $ordre->id_biometrie_import,
                'nature' => $ordre->nature, 'parent' => $ordre->id_import_parent,
                'entite_id' => $ordre->id_entite, 'entite' => $ordre->entite_nom, 'banque' => $ordre->banque_nom,
                'cycle_id' => $cycle, 'filiere_id' => $filiere, 'niveau_id' => $niveau, 'specialite_id' => $specialite,
                'debut' => $ordre->date_debut, 'fin' => $ordre->date_fin,
                'enseignants' => $items->count(), 'brut' => round($items->sum('brut_fiscal'), 2),
                'sanction_retenue' => $sanctionIncomplete ? null : round($details->sum('sanction_retenue'), 2),
                'impot' => round($items->sum('impot'), 2), 'frais' => round($items->sum('frais_transfert'), 2),
                'net' => round($items->sum('net_a_payer'), 2)];
        })->values();

        $noms = ['cycle' => \App\Models\cycle::pluck('nom_cycle', 'id'), 'filiere' => \App\Models\filiere::pluck('nom_filiere', 'id'),
            'niveau' => \App\Models\niveau::pluck('nom_niveau', 'id'), 'specialite' => \App\Models\specialite::pluck('nom_specialite', 'id')];
        foreach (['emplois', 'consolidations', 'sansOrdre', 'requetesSansOrdre', 'banque'] as $variable) {
            $$variable = $$variable->map(function ($row) use ($noms, $variable) {
                foreach ($noms as $type => $libelles) {
                    $id = $row[$type.'_id'] ?? null;
                    $row[$type] = $id ? ($libelles[$id] ?? ucfirst($type).' #'.$id) : ($variable === 'banque' ? 'Non ventilé' : 'Non renseigné');
                }
                return $row;
            })->sortBy(fn($row) => implode('|', [$row['entite'], $row['cycle'], $row['filiere'], $row['niveau'], $row['specialite']]))->values();
        }

        return compact('emplois', 'consolidations', 'sansOrdre', 'requetesSansOrdre', 'banque', 'partiels');
    }

    public function emplois(Collection $cours, Carbon $debut, Carbon $fin, ?float $tauxDefaut): Collection
    {
        $resultat = collect(); $vus = [];
        foreach ($cours as $item) {
            $start = $item->date_debut->copy()->startOfDay()->max($debut);
            $end = $item->date_fin->copy()->startOfDay()->min($fin);
            foreach ($item->seances as $seance) {
                $plage = $seance->plage;
                if (!$plage || $plage->type_plage !== 'cours') { continue; }
                $jour = $start->copy()->addDays(((int) $seance->jour_semaine - $start->dayOfWeekIso + 7) % 7);
                for (; $jour->lte($end); $jour->addWeek()) {
                    $sujet = $item->programme?->type_matiere === 'transversale'
                        ? 'matiere-'.$item->programme->id_matiere : 'programme-'.$item->id_programme_specialite;
                    $key = implode('|', [$item->id_personnel, $jour->toDateString(), $seance->id_plage_horaire, $sujet]);
                    if (isset($vus[$key])) { continue; }
                    $vus[$key] = true;
                    $startTime = Carbon::parse($jour->toDateString().' '.$plage->heure_debut);
                    $endTime = Carbon::parse($jour->toDateString().' '.$plage->heure_fin);
                    $duree = $plage->duree_payable !== null ? (float) $plage->duree_payable : round($startTime->diffInMinutes($endTime) / 60, 2);
                    $rate = $item->taux_horaire?->montant ?? $tauxDefaut;
                    $resultat->push(['entite_id' => $item->id_entite, 'cycle_id' => $item->id_cycle, 'filiere_id' => $item->id_filiere, 'niveau_id' => $item->id_niveau, 'specialite_id' => $item->id_specialite,
                        'entite' => $item->programme?->entite?->nom_entite ?? 'Entité #'.$item->id_entite,
                        'specialite' => $item->programme?->specialite?->nom_specialite ?? 'Spécialité #'.$item->id_specialite,
                        'prevu' => $rate === null ? 0 : round($duree * $rate, 2), 'sans_taux' => $rate === null ? 1 : 0]);
                }
            }
        }
        return $resultat->groupBy(fn($r) => implode('|', [$r['entite_id'], $r['cycle_id'], $r['filiere_id'], $r['niveau_id'], $r['specialite_id']]))->map(fn($items) => [
            'entite_id' => $items->first()['entite_id'], 'cycle_id' => $items->first()['cycle_id'], 'filiere_id' => $items->first()['filiere_id'], 'niveau_id' => $items->first()['niveau_id'], 'specialite_id' => $items->first()['specialite_id'],
            'entite' => $items->first()['entite'], 'specialite' => $items->first()['specialite'],
            'seances' => $items->count(), 'prevu' => round($items->sum('prevu'), 2), 'sans_taux' => $items->sum('sans_taux'),
        ])->sortBy(fn($r) => $r['entite'].'|'.$r['specialite'])->values();
    }

    /** Retient la dernière source ordonnée pour chaque import initial, enseignant, entité et mois. */
    public function heuresAvecOrdre(Collection $heures, Collection $lignes): Collection
    {
        $ordresParBeneficiaire = $lignes->filter(fn($l) => $l->virement && $l->virement->valide_at)
            ->groupBy(fn($l) => ($l->virement->id_import_parent ?: $l->id_biometrie_import).'|'.$l->id_personnel.'|'.$l->id_entite);

        return $heures->filter(function ($h) use ($ordresParBeneficiaire) {
            $parent = $h->import?->id_import_parent ?: $h->id_biometrie_import;
            $key = $parent.'|'.$h->id_personnel.'|'.$h->id_entite;
            $date = $h->date_seance;
            $ordre = $ordresParBeneficiaire->get($key, collect())->filter(function ($ligne) use ($date) {
                $v = $ligne->virement;
                return $v->date_debut->lte($date) && $v->date_fin->gte($date)
                    && (!$v->mois_requete || $v->mois_requete->format('Y-m') === $date->format('Y-m'));
            })->sortByDesc(fn($ligne) => $ligne->virement->id)->first();
            return $ordre && (int) $ordre->id_biometrie_import === (int) $h->id_biometrie_import;
        })->values();
    }

    /** Les requêtes en attente sont distinguées des imports initiaux, car elles recopient leurs séances. */
    public function heuresSansOrdre(Collection $heures, Collection $lignes, bool $requetes): Collection
    {
        $ordres = $lignes->filter(fn($l) => $l->virement && $l->virement->valide_at)
            ->groupBy(fn($l) => ($l->virement->id_import_parent ?: $l->id_biometrie_import).'|'.$l->id_personnel.'|'.$l->id_entite);
        return $heures->filter(function ($h) use ($ordres, $requetes) {
            $parent = $h->import?->id_import_parent;
            if ((bool) $parent !== $requetes) { return false; }
            $key = ($parent ?: $h->id_biometrie_import).'|'.$h->id_personnel.'|'.$h->id_entite;
            return !$ordres->get($key, collect())->contains(function ($ligne) use ($h, $requetes) {
                $v = $ligne->virement;
                return (!$requetes || (int) $ligne->id_biometrie_import === (int) $h->id_biometrie_import)
                    && $v->date_debut->lte($h->date_seance) && $v->date_fin->gte($h->date_seance)
                    && (!$v->mois_requete || $v->mois_requete->format('Y-m') === $h->date_seance->format('Y-m'));
            });
        })->values();
    }

    public function consolidations(Collection $heures): Collection
    {
        return $heures->groupBy(fn($h) => implode('|', [$h->id_biometrie_import, $h->id_entite, $h->id_cycle, $h->id_filiere, $h->id_niveau, $h->id_specialite]))
            ->map(function ($items) {
                $h = $items->first();
                return ['import' => $h->id_biometrie_import, 'parent' => $h->import?->id_import_parent, 'entite_id' => $h->id_entite, 'cycle_id' => $h->id_cycle, 'filiere_id' => $h->id_filiere, 'niveau_id' => $h->id_niveau, 'specialite_id' => $h->id_specialite, 'entite' => $h->cours?->programme?->entite?->nom_entite ?? 'Entité #'.$h->id_entite,
                    'specialite' => $h->cours?->programme?->specialite?->nom_specialite ?? 'Spécialité #'.$h->id_specialite,
                    'seances' => $items->count(),
                    'prevu' => round($items->sum(fn($h) => $h->duree_prevue * $h->montant_taux), 2),
                    'realise' => round($items->sum('montant_total'), 2),
                    'coupe' => round($items->sum(fn($h) => max($h->duree_prevue * $h->montant_taux - $h->montant_total, 0)), 2),
                    'sanction_calculee' => round($items->sum(fn($h) => $h->sanction_annulee ? 0 : max($h->duree_prevue - $h->duree_realisee, 0) * $h->montant_taux), 2)];
            })->sortBy(fn($r) => $r['entite'].'|'.sprintf('%010d', $r['import']).'|'.$r['specialite'])->values();
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{BiometrieImport, LigneVirementVacataire, personnel};
use App\Services\BulletinsVacataires;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

class HistoriqueEnseignantController extends Controller
{
    private function selection(Request $request): array
    {
        $data = $request->validate([
            'id_personnel' => 'nullable|integer|exists:personnels,id',
            'date_debut' => 'nullable|date',
            'date_fin' => 'nullable|date'.($request->filled('date_debut') ? '|after_or_equal:date_debut' : ''),
        ]);
        $personnel = !empty($data['id_personnel']) ? personnel::findOrFail($data['id_personnel']) : null;
        $imports = collect();
        if ($personnel) {
            $imports = BiometrieImport::pourEnseignants()
                ->where(function ($q) use ($personnel) {
                    $q->whereHas('heures_realisees', fn($h) => $h->where('id_personnel', $personnel->id))
                        ->orWhereHas('pointages', fn($p) => $p->where('id_personnel', $personnel->id))
                        ->orWhereIn('id', LigneVirementVacataire::where('id_personnel', $personnel->id)->select('id_biometrie_import'));
                })
                ->when($data['date_debut'] ?? null, fn($q, $d) => $q->whereDate('date_fin', '>=', $d))
                ->when($data['date_fin'] ?? null, fn($q, $d) => $q->whereDate('date_debut', '<=', $d))
                ->withCount(['heures_realisees as heures_personnel_count' => fn($q) => $q->where('id_personnel', $personnel->id),
                    'pointages as pointages_personnel_count' => fn($q) => $q->where('id_personnel', $personnel->id)])
                ->orderByDesc('date_debut')->orderByDesc('id')->get();
        }
        return [$data, $personnel, $imports];
    }

    public function index(Request $request)
    {
        [$data, $personnel, $imports] = $this->selection($request);
        $archives = $personnel ? LigneVirementVacataire::where('id_personnel', $personnel->id)->whereIn('id_biometrie_import', $imports->pluck('id'))->pluck('id_biometrie_import')->all() : [];
        $retenues = $personnel ? LigneVirementVacataire::where('id_personnel', $personnel->id)
            ->whereIn('id_biometrie_import', $imports->pluck('id'))->with('virement')->orderBy('id')->get()
            ->flatMap(function ($ligne) {
                return collect($ligne->details ?? [])->map(function ($detail) use ($ligne) {
                    return ['import' => $ligne->id_biometrie_import, 'ordre' => $ligne->id_virement,
                        'entite' => $ligne->virement?->entite_nom ?? '-', 'mois' => $detail['mois'] ?? '-',
                        'sanction' => array_key_exists('sanction_retenue', $detail) ? (float) $detail['sanction_retenue'] : null];
                });
            })->values() : collect();
        return view('Admin.EmploiTemps.historique_enseignant.index', compact('data', 'personnel', 'imports', 'archives', 'retenues') + [
            'title' => 'Historique par enseignant',
            'personnels' => personnel::where(function ($q) {
                $q->whereHas('cours_enseignants')
                    ->orWhereIn('id', \App\Models\HeureRealiseeEnseignant::select('id_personnel'))
                    ->orWhereIn('id', LigneVirementVacataire::select('id_personnel'))
                    ->orWhereIn('id', \App\Models\BiometriePointage::whereNotNull('id_personnel')->select('id_personnel'));
            })->orderBy('nom')->get(),
        ]);
    }

    public function synthese(Request $request)
    {
        [$data, $personnel, $imports] = $this->selection($request);
        abort_unless($personnel, 422, 'Selectionnez un enseignant.');
        $rows = collect();
        foreach ($imports as $import) {
            $bulletin = (new BulletinsVacataires())->pourImport($import, $personnel->id)->first();
            if (!$bulletin) {
                $rows->push(['import' => $import, 'ligne' => null]);
                continue;
            }
            foreach ($bulletin['entites'] as $ligne) {
                $rows->push(['import' => $import, 'ligne' => $ligne]);
            }
        }
        $rows = $rows->sortBy(fn($row) => ($row['ligne']['entite_nom'] ?? 'zzz').'|'.sprintf('%010d', $row['import']->id))->values();
        $viewData = compact('data', 'personnel', 'rows') + ['title' => 'Synthese des paiements par enseignant'];
        if ($request->input('pdf') === '1') {
            return Pdf::loadView('Admin.EmploiTemps.historique_enseignant.document', $viewData)->setPaper('a4', 'landscape')->download('synthese_enseignant_'.$personnel->id.'.pdf');
        }
        return view('Admin.EmploiTemps.historique_enseignant.synthese', $viewData);
    }

    public function pointages(Request $request, BiometrieImport $import)
    {
        abort_unless($import->concerneEnseignants(), 404);
        $data = $request->validate(['id_personnel' => 'required|integer|exists:personnels,id']);
        $personnel = personnel::findOrFail($data['id_personnel']);
        $pointages = $import->pointages()->where('id_personnel', $personnel->id)->orderBy('date_heure_pointage')->get();
        return Pdf::loadView('Admin.EmploiTemps.historique_enseignant.pointages', compact('personnel', 'import', 'pointages'))->setPaper('a4')->stream('pointages_import_'.$import->id.'_enseignant_'.$personnel->id.'.pdf');
    }
}

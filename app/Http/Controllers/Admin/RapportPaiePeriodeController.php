<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\RapportPaiePeriode;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;

class RapportPaiePeriodeController extends Controller
{
    public function index(Request $request)
    {
        $donnees = $this->donnees($request);
        return view('Admin.EmploiTemps.rapport_paie_periode.index', $donnees);
    }

    public function pdf(Request $request)
    {
        $donnees = $this->donnees($request);
        return Pdf::loadView('Admin.EmploiTemps.rapport_paie_periode.pdf', $donnees)
            ->setPaper('a4', 'landscape')->stream('rapport_paie_periode.pdf');
    }

    private function donnees(Request $request): array
    {
        $request->validate(['date_debut' => 'nullable|date', 'date_fin' => 'nullable|date|after_or_equal:date_debut']);
        $debut = $request->filled('date_debut') ? Carbon::parse($request->date_debut)->startOfDay() : now()->startOfMonth()->startOfDay();
        $fin = $request->filled('date_fin') ? Carbon::parse($request->date_fin)->startOfDay() : now()->endOfMonth()->startOfDay();
        if ($fin->lt($debut)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['date_fin' => 'La fin doit suivre le début.']);
        }
        return ['title' => 'Rapport de paie des enseignants', 'debut' => $debut, 'fin' => $fin]
            + (new RapportPaiePeriode())->calculer($debut, $fin);
    }
}

<p><strong>Période des séances : {{ $debut->format('d/m/Y') }} au {{ $fin->format('d/m/Y') }}</strong>. Montants en FCFA.</p>
<p>Ce rapport concerne les cours enseignants. Les données des permanents hors cours ne sont pas incluses. Les ordres validés sont des archives : ils ne prouvent ni l'exécution bancaire ni le versement de l'impôt au Trésor.</p>
<p>Les impôts et frais de virement ci-dessous proviennent des ordres validés entièrement compris dans la période. Les ordres partiellement compris sont signalés dans l'entité concernée et exclus de ces montants.</p>

@php
    $entitesRapport = collect()->concat($emplois)->concat($consolidations)->concat($sansOrdre)->concat($requetesSansOrdre)->concat($banque)
        ->map(fn($r) => ['id' => $r['entite_id'], 'nom' => $r['entite']])
        ->concat($partiels->map(fn($ordre) => ['id' => $ordre->id_entite, 'nom' => $ordre->entite_nom]))
        ->unique('id')->sortBy('nom')->values();
@endphp

<h3>Impôts et frais de virement par entité</h3>
<div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>Entité</th><th>Impôt archivé</th><th>Frais de virement archivés</th><th>Net des ordres inclus</th></tr></thead><tbody>
@forelse($entitesRapport as $entiteRapport)
    @php($ordresEntite = $banque->where('entite_id', $entiteRapport['id']))
    <tr><td>{{ $entiteRapport['nom'] }}</td>
    @if($ordresEntite->isEmpty())<td colspan="3">Aucun ordre entièrement inclus dans la période</td>
    @else<td class="montant">{{ number_format($ordresEntite->sum('impot'), 2, ',', ' ') }}</td><td class="montant">{{ number_format($ordresEntite->sum('frais'), 2, ',', ' ') }}</td><td class="montant">{{ number_format($ordresEntite->sum('net'), 2, ',', ' ') }}</td>@endif</tr>
@empty<tr><td colspan="4">Aucune donnée sur cette période.</td></tr>@endforelse
</tbody><tfoot><tr><th>Total des ordres inclus</th><th class="montant">{{ number_format($banque->sum('impot'), 2, ',', ' ') }}</th><th class="montant">{{ number_format($banque->sum('frais'), 2, ',', ' ') }}</th><th class="montant">{{ number_format($banque->sum('net'), 2, ',', ' ') }}</th></tr></tfoot></table></div>

@foreach($entitesRapport as $entiteRapport)
    <h2 class="rapport-entite">Entité : {{ $entiteRapport['nom'] }}</h2>
    @include('Admin.EmploiTemps.rapport_paie_periode.entite', [
        'emplois' => $emplois->where('entite_id', $entiteRapport['id']),
        'consolidations' => $consolidations->where('entite_id', $entiteRapport['id']),
        'sansOrdre' => $sansOrdre->where('entite_id', $entiteRapport['id']),
        'requetesSansOrdre' => $requetesSansOrdre->where('entite_id', $entiteRapport['id']),
        'banque' => $banque->where('entite_id', $entiteRapport['id']),
        'partiels' => $partiels->where('id_entite', $entiteRapport['id']),
    ])
@endforeach

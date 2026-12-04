<h3>Décomposition des droits et du complément</h3>
<p>Le droit révisé et le montant déjà couvert sont indiqués lorsqu'ils sont disponibles dans le bulletin. Le complément brut est calculé après déduction des montants déjà couverts. Le net provisoire est avant frais ; un ordre archivé ne prouve pas son exécution bancaire. Les séances de référence ne sont pas nécessairement impayées individuellement.</p>
@foreach($bulletins as $bulletin)
<h3>{{ $bulletin['nom'] }}</h3>
<table><thead><tr><th>Entité</th><th>Statut</th><th>Droit brut révisé</th><th>Déjà couvert</th><th>Complément brut fiscal</th><th>Impôt</th><th>Frais de virement</th><th>Net</th></tr></thead><tbody>
@foreach($bulletin['entites'] as $ligne)
@php
    $detailsDroit = collect($ligne['details'] ?? []);
    $droitDisponible = $detailsDroit->isNotEmpty() && $detailsDroit->every(fn($detail) => isset($detail['droit_revise'], $detail['deja_couvert']));
@endphp
<tr><td>{{ $ligne['entite_nom'] }}</td><td>{{ $ligne['valide'] ? 'Ordre validé' : 'Provisoire' }}</td>
<td class="right">{{ $droitDisponible ? number_format($detailsDroit->sum('droit_revise'), 2, ',', ' ') : 'Non disponible' }}</td>
<td class="right">{{ $droitDisponible ? number_format($detailsDroit->sum('deja_couvert'), 2, ',', ' ') : 'Non disponible' }}</td>
@foreach(['brut_fiscal', 'impot', 'frais_transfert', 'net_a_payer'] as $cle)<td class="right">{{ number_format($ligne[$cle], 2, ',', ' ') }}</td>@endforeach</tr>
@endforeach
</tbody></table>
@endforeach

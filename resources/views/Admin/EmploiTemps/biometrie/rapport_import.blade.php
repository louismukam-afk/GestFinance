<!DOCTYPE html>
<html lang="fr"><head>
    <meta charset="utf-8"><title>{{ $title }}</title>
    <style>
        @page { margin: 28px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #171717; }
        h1 { font-size: 17px; margin: 0 0 12px; }
        h2 { font-size: 14px; margin: 20px 0 8px; page-break-after: avoid; }
        h3 { font-size: 11px; margin: 12px 0 6px; page-break-after: avoid; }
        p { margin: 6px 0 12px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        th, td { border: 1px solid #999; padding: 5px; vertical-align: top; }
        th { background: #ededed; text-align: left; }
        tr { page-break-inside: avoid; }
        .right { text-align: right; white-space: nowrap; }
        .muted { color: #555; }
    </style>
</head><body>
    <h1>{{ $title }}</h1>
    <p><strong>Import #{{ $import->id }} - {{ $import->libelle }}</strong><br>
    Periode : {{ $import->date_debut->format('d/m/Y') }} au {{ $import->date_fin->format('d/m/Y') }}.
    Pointages : {{ $import->total_lignes }} ; non associes : {{ $import->total_non_associees }}.</p>
    @if($import->estRequete() && $rapport === 'discipline')
        <p class="muted">Plages modifiees par la requete. Les variations par plage sont des montants bruts calcules, avant plafonnement et impots ; elles ne constituent pas une preuve de paiement.</p>
        @forelse($corrections as $enseignant)
            <h2>{{ $enseignant['enseignant'] }}</h2>
            <table><thead><tr><th>Date / plage</th><th>Matiere</th><th>Decision</th><th>Sanction avant / apres</th><th>Variation sanction</th><th>Heures avant / apres</th><th>Variation brut heures</th><th>Justification</th></tr></thead><tbody>
            @foreach($enseignant['corrections'] as $correction)
                <tr><td>{{ $correction['date'] }}<br>{{ $correction['plage'] }}</td><td>{{ $correction['matiere'] }}</td><td>{{ $correction['type'] }}</td>
                <td class="right">{{ $correction['sanction_avant'] === null ? 'Non disponible' : number_format($correction['sanction_avant'], 2, ',', ' ') }} / {{ number_format($correction['sanction_apres'], 2, ',', ' ') }}</td>
                <td class="right">{{ $correction['sanction_levee'] === null ? 'Non disponible' : number_format($correction['sanction_levee'], 2, ',', ' ') }}</td>
                <td class="right">{{ $correction['heures_avant'] === null ? 'Non disponible' : number_format($correction['heures_avant'], 2, ',', ' ') }} / {{ number_format($correction['heures_apres'], 2, ',', ' ') }}</td>
                <td class="right">{{ $correction['heures_montant'] === null ? 'Non disponible' : number_format($correction['heures_montant'], 2, ',', ' ') }}</td><td>{{ $correction['observation'] }}</td></tr>
            @endforeach
            </tbody></table>
            @php($bulletin = $bulletins->get($enseignant['id_personnel']))
            @if($bulletin)
                <p><strong>Total net de la requete : {{ number_format($bulletin['net_a_payer'], 2, ',', ' ') }} FCFA</strong> — {{ $bulletin['statut'] }}. Le net provisoire est avant frais de transfert ; une ligne validee correspond a un ordre archive et ne prouve pas son execution.</p>
                <table><thead><tr><th>Entite</th><th>Statut</th><th>Brut fiscal</th><th>Impot</th><th>Frais</th><th>Net a payer</th></tr></thead><tbody>
                @foreach($bulletin['entites'] as $ligne)<tr><td>{{ $ligne['entite_nom'] }}</td><td>{{ $ligne['valide'] ? 'Valide' : 'Provisoire' }}</td>@foreach(['brut_fiscal', 'impot', 'frais_transfert', 'net_a_payer'] as $cle)<td class="right">{{ number_format($ligne[$cle], 2, ',', ' ') }}</td>@endforeach</tr>@endforeach
                </tbody></table>
            @else
                <p>Aucun montant payable disponible dans le bulletin pour cette requete.</p>
            @endif
        @empty<p>Aucune plage corrigee dans cette requete.</p>@endforelse
    @elseif($rapport === 'discipline')
        <p class="muted">Constats issus des horaires planifies et des heures consolidees de cet import. Une presence non etablie ou un pointage incomplet reste a verifier. Les pointages non associes ne permettent pas d'attribuer une absence a un enseignant.</p>
        @foreach($groupes as $groupe)
            <h2>Specialite : {{ $groupe['specialite'] }}</h2>
            @foreach($groupe['enseignants'] as $enseignant)
                <h3>{{ $enseignant['enseignant'] }} - {{ $enseignant['mois'] }}</h3>
                <p>Prevu : {{ number_format($enseignant['heures_prevues'], 2, ',', ' ') }} h ; realise : {{ number_format($enseignant['heures_realisees'], 2, ',', ' ') }} h ; non realise : {{ number_format($enseignant['heures_non_comptabilisees'], 2, ',', ' ') }} h.</p>
                @forelse($enseignant['evenements']->chunk(12) as $evenements)
                    <table>
                        <thead><tr><th>Date</th><th>Matiere</th><th>Plage prevue</th><th>Constat</th><th>Heures non realisees</th><th>Justification</th><th>Observation</th></tr></thead>
                        <tbody>
                            @foreach($evenements as $evenement)
                                <tr><td>{{ $evenement['date'] }}</td><td>{{ $evenement['matiere'] }}</td><td>{{ $evenement['plage'] }}</td><td>{{ $evenement['nature'] }}</td><td class="right">{{ number_format($evenement['manquantes'], 2, ',', ' ') }} h</td><td>{{ str_replace('_', ' ', $evenement['statuts']) }}</td><td>{{ $evenement['observation'] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                @empty
                    <p>Aucune anomalie relevee sur les plages consolidees.</p>
                @endforelse
            @endforeach
        @endforeach
    @else
        @if($import->estRequete())
        @if(str_contains((string) $import->observations, '[REGULARISATION_DROIT_INTEGRAL]'))<p class="muted">Ce rapport présente les retards avec sanction calculée levée et les corrections de requêtes antérieures sans ordre validé, reprises dans cette régularisation. Ces dernières peuvent concerner une absence ou une présence et ne représentent pas nécessairement une sanction de retard. Les bulletins peuvent inclure des droits initiaux non encore virés. Les ordres archivés ne prouvent pas leur exécution bancaire.</p>@endif
        <p class="muted">{{ ($avecContexte ?? false) ? 'Les plages corrigées et les autres séances de référence du mois des enseignants et entités concernés sont affichées pour expliquer le droit révisé. Une séance de référence ne signifie pas qu’elle reste impayée.' : 'Seules les plages corrigées par cette requête figurent dans le tableau.' }} Le budget, le brut réalisé, la coupe et la sanction calculée concernent chaque plage après correction. Les tirets ne sont pas des montants nuls : les sanctions retenues et le montant payable sont calculés sur l'ensemble du mois et ne peuvent pas être attribués à chaque cours.</p>
        @if(($avecContexte ?? false) && $finances->contains(fn($ligne) => $ligne['nature_plage'] === 'Correction — origine à vérifier'))<p><strong>Origine à vérifier :</strong> certaines corrections subsistent dans la régularisation, mais leur dossier d'origine regroupé n'est plus disponible. Il faut vérifier leur historique et les paiements antérieurs avant un virement.</p>@endif
        @else
        <p class="muted">Montants en FCFA. La coupe correspond aux heures non realisees au taux de chaque plage. La sanction supplementaire est plafonnee au brut realise pour chaque enseignant et chaque mois. Le net est un montant a payer, et non une preuve de paiement.</p>
        @endif
        @foreach($finances->chunk(25) as $lignes)
            <table>
                <thead><tr><th>Enseignant</th>@if($import->estRequete())<th>Cours</th><th>Date de seance</th>@if($avecContexte ?? false)<th>Nature</th>@endif @endif<th>Mois</th><th>Budget prevu</th><th>Brut realise</th><th>Coupe heures</th><th>Sanction calculee</th><th>Sanction retenue</th><th>Sanction non imputable</th><th>Net a payer</th><th>Impact total</th></tr></thead>
                <tbody>
                    @foreach($lignes as $ligne)
                        <tr><td>{{ $ligne['enseignant'] }}</td>@if($import->estRequete())<td>{{ $ligne['matiere'] }} (#{{ $ligne['id_cours'] }})</td><td>{{ $ligne['date_seance'] }}</td>@if($avecContexte ?? false)<td>{{ $ligne['nature_plage'] }}</td>@endif @endif<td>{{ $ligne['mois'] }}</td>
                            @foreach(['montant_prevu', 'montant_brut', 'coupe_heures', 'montant_sanction', 'sanction_retenue', 'sanction_non_imputable', 'montant_total', 'impact_total'] as $cle)
                                <td class="right">{{ $import->estRequete() && in_array($cle, ['sanction_retenue', 'sanction_non_imputable', 'montant_total', 'impact_total']) ? '—' : number_format($ligne[$cle], 0, ',', ' ') }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
                @if($loop->last && !$import->estRequete())
                    <tfoot><tr><th colspan="{{ $import->estRequete() ? 3 : 2 }}">TOTAL GENERAL</th>
                        @foreach(['montant_prevu', 'montant_brut', 'coupe_heures', 'montant_sanction', 'sanction_retenue', 'sanction_non_imputable', 'montant_total', 'impact_total'] as $cle)
                            <th class="right">{{ $import->estRequete() && in_array($cle, ['sanction_retenue', 'sanction_non_imputable', 'montant_total', 'impact_total']) ? '—' : number_format($finances->sum($cle), 0, ',', ' ') }}</th>
                        @endforeach
                    </tr></tfoot>
                @endif
            </table>
        @endforeach
        @if($import->estRequete())
        @if($avecContexte ?? false)
        <h2>Sanctions mensuelles recalculées</h2>
        <p class="muted">Ces montants sont calculés sur les séances mensuelles affichées, avant impôt. La sanction retenue est plafonnée au brut ; elle n'indique pas une retenue bancaire déjà effectuée. Pour le complément de la requête, consulter la décomposition du bulletin.</p>
        <table><thead><tr><th>Enseignant</th><th>Mois</th><th>Brut réalisé</th><th>Sanction calculée</th><th>Sanction retenue calculée</th><th>Sanction non imputable calculée</th><th>Après sanction, avant impôt</th></tr></thead><tbody>
        @foreach($financesMensuelles as $mensuel)<tr><td>{{ $mensuel['enseignant'] }}</td><td>{{ $mensuel['mois'] }}</td>@foreach(['montant_brut','montant_sanction','sanction_retenue','sanction_non_imputable','montant_total'] as $champ)<td class="right">{{ number_format($mensuel[$champ], 2, ',', ' ') }}</td>@endforeach</tr>@endforeach
        </tbody></table>
        @include('Admin.EmploiTemps.biometrie.decomposition_bulletins', ['bulletins' => $bulletins])
        @endif
        <h2>Detail des corrections et des complements</h2>
        <p class="muted">La variation de sanction est calculee avant plafonnement : elle ne prouve pas qu'une retenue a ete prelevee ou remboursee. La variation des heures est exprimee en brut, avant impots. Le bulletin indique le complement reellement calcule et son statut.</p>
        <h3>Montants de sanction a restituer - estimation</h3>
        <p class="muted">La restitution estimee compare les sanctions imputables avant et apres correction sur l'ensemble du mois de l'enseignant. Elle doit etre rapprochee des ordres valides ; elle ne prouve pas qu'une somme a deja ete retenue. Les heures confirmees sont affichees separement et ne sont pas comprises dans ce total.</p>
        <table><thead><tr><th>Enseignant</th><th>Mois</th><th>Sanction a restituer (brut estime)</th><th>Heures confirmees (variation brute)</th></tr></thead><tbody>
        @forelse($restitutions as $restitution)<tr><td>{{ $restitution['enseignant'] }}</td><td>{{ $restitution['mois'] }}</td><td class="right">{{ $restitution['restitution'] === null ? 'Non disponible' : number_format($restitution['restitution'], 2, ',', ' ') }}</td><td class="right">{{ $restitution['heures'] === null ? 'Non disponible' : number_format($restitution['heures'], 2, ',', ' ') }}</td></tr>@empty<tr><td colspan="4">Aucune correction.</td></tr>@endforelse
        </tbody><tfoot><tr><th colspan="2">Total sanctions a restituer</th><th class="right">{{ $restitutions->contains(fn($r) => $r['restitution'] === null) ? 'Incomplet' : number_format($restitutions->sum('restitution'), 2, ',', ' ') }}</th><th class="right">{{ $restitutions->contains(fn($r) => $r['heures'] === null) ? 'Incomplet' : number_format($restitutions->sum('heures'), 2, ',', ' ') }}</th></tr></tfoot></table>
        @forelse($corrections as $enseignant)
            <h3>{{ $enseignant['enseignant'] }}</h3>
            <table><thead><tr><th>Date / plage</th><th>Cours</th><th>Decision</th><th>Sanction avant / apres</th><th>Sanction levee calculee</th><th>Heures avant / apres</th><th>Heures reintegrees en brut</th></tr></thead><tbody>
            @foreach($enseignant['corrections'] as $c)<tr><td>{{ $c['date'] }}<br>{{ $c['plage'] }}</td><td>{{ $c['matiere'] }}</td><td>{{ $c['type'] }}</td><td>{{ $c['sanction_avant'] === null ? 'Non disponible' : number_format($c['sanction_avant'], 2, ',', ' ') }} / {{ number_format($c['sanction_apres'], 2, ',', ' ') }}</td><td>{{ $c['sanction_levee'] === null ? 'Non disponible' : number_format($c['sanction_levee'], 2, ',', ' ') }}</td><td>{{ $c['heures_avant'] === null ? 'Non disponible' : number_format($c['heures_avant'], 2, ',', ' ') }} / {{ number_format($c['heures_apres'], 2, ',', ' ') }}</td><td>{{ $c['heures_montant'] === null ? 'Non disponible' : number_format($c['heures_montant'], 2, ',', ' ') }}</td></tr>@endforeach
            </tbody></table>
            @php($bulletin = $bulletins->get($enseignant['id_personnel']))
            @if($bulletin)
                <p class="muted">Le bulletin ci-dessous presente le complement calcule pour la requete. Il inclut les heures confirmees et les variations de sanctions et d'impots ; le montant initial reste rattache a l'import initial. Les anciens ordres valides conservent leur montant archive.</p>
                <table><thead><tr><th>Entite</th><th>Statut</th><th>Complement brut fiscal</th><th>Impot</th><th>Frais</th><th>Net a payer</th></tr></thead><tbody>
                @foreach($bulletin['entites'] as $ligne)<tr><td>{{ $ligne['entite_nom'] }}</td><td>{{ $ligne['valide'] ? 'Valide' : 'Provisoire' }}</td>@foreach(['brut_fiscal', 'impot', 'frais_transfert', 'net_a_payer'] as $cle)<td class="right">{{ number_format($ligne[$cle], 2, ',', ' ') }}</td>@endforeach</tr>@endforeach
                </tbody></table><p><strong>Total net de la requete : {{ number_format($bulletin['net_a_payer'], 2, ',', ' ') }} FCFA</strong> ({{ $bulletin['statut'] }} ; provisoire avant frais, ordre valide sans preuve d'execution).</p>
            @else<p>Aucun complement payable disponible dans le bulletin pour cette requete.</p>@endif
        @empty<p>Aucune plage corrigee dans cette requete.</p>@endforelse
        @else
        <p>Sanctions calculees non imputables faute de brut suffisant : <strong>{{ number_format($finances->sum('sanction_non_imputable'), 0, ',', ' ') }} FCFA</strong>.</p>
        <p><strong>Bilan :</strong> budget prevu {{ number_format($finances->sum('montant_prevu'), 0, ',', ' ') }} = net a payer {{ number_format($finances->sum('montant_total'), 0, ',', ' ') }} + coupes horaires {{ number_format($finances->sum('coupe_heures'), 0, ',', ' ') }} + sanctions retenues {{ number_format($finances->sum('sanction_retenue'), 0, ',', ' ') }} FCFA.</p>
        @endif
    @endif
</body></html>

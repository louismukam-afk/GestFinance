<?php

namespace App\Services;

use InvalidArgumentException;

/** Projection chronologique, en centimes, d'un registre de sanctions. */
class RegistreSanctions
{
    public function calculer(array $operations): array
    {
        $sanctions = [];
        $resultats = [];
        foreach ($operations as $operation) {
            $type = $operation['type'] ?? null;
            $id = $operation['id'] ?? null;
            $montant = $operation['montant'] ?? null;
            if (!is_string($id) || $id === '' || !is_int($montant) || $montant < 0) {
                throw new InvalidArgumentException('Identifiant et montant en centimes requis.');
            }
            $resultat = ['id' => $id, 'type' => $type, 'retenu' => 0, 'payable' => 0, 'remboursement' => 0];
            if ($type === 'sanction') {
                if (isset($sanctions[$id])) { throw new InvalidArgumentException('Sanction deja enregistree.'); }
                $sanctions[$id] = ['initial' => $montant, 'annule' => 0, 'restant' => $montant, 'recouvre' => 0];
            } elseif ($type === 'revenu') {
                $disponible = $montant;
                foreach ($sanctions as &$sanction) {
                    $retenu = min($disponible, $sanction['restant']);
                    $sanction['restant'] -= $retenu;
                    $sanction['recouvre'] += $retenu;
                    $disponible -= $retenu;
                    $resultat['retenu'] += $retenu;
                    if (!$disponible) { break; }
                }
                unset($sanction);
                $resultat['payable'] = $disponible;
            } elseif ($type === 'annulation') {
                $source = $operation['sanction_id'] ?? null;
                if (!isset($sanctions[$source]) || $montant > $sanctions[$source]['initial'] - $sanctions[$source]['annule']) {
                    throw new InvalidArgumentException('Annulation superieure a la sanction disponible.');
                }
                $sanction = &$sanctions[$source];
                $surDette = min($montant, $sanction['restant']);
                $sanction['restant'] -= $surDette;
                $resultat['remboursement'] = $montant - $surDette;
                $sanction['recouvre'] -= $resultat['remboursement'];
                $sanction['annule'] += $montant;
                unset($sanction);
            } else {
                throw new InvalidArgumentException('Type de mouvement inconnu.');
            }
            $resultat['dette'] = array_sum(array_column($sanctions, 'restant'));
            $resultats[] = $resultat;
        }
        return ['operations' => $resultats, 'sanctions' => $sanctions];
    }
}

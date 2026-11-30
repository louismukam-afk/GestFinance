<?php

namespace App\Services;

use InvalidArgumentException;

/** Calcul en centimes ; les mouvements doivent etre fournis dans leur ordre chronologique. */
class CalculReportSanctions
{
    public function calculer(array $mouvements): array
    {
        $dette = 0;
        $resultat = [];
        foreach ($mouvements as $mouvement) {
            $revenu = $mouvement['revenu'] ?? null;
            $sanction = $mouvement['sanction'] ?? null;
            if (!is_int($revenu) || !is_int($sanction) || $revenu < 0 || $sanction < 0) {
                throw new InvalidArgumentException('Les montants doivent etre des centimes entiers positifs.');
            }
            $avant = $dette;
            $total = $avant + $sanction;
            $retenu = min($revenu, $total);
            $dette = $total - $retenu;
            $resultat[] = [
                'dette_avant' => $avant,
                'sanction' => $sanction,
                'retenue' => $retenu,
                'revenu_payable' => $revenu - $retenu,
                'dette_apres' => $dette,
                'solde' => -$dette,
            ];
        }
        return $resultat;
    }
}

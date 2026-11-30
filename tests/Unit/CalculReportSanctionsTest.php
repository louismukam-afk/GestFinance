<?php

namespace Tests\Unit;

use App\Services\CalculReportSanctions;
use PHPUnit\Framework\TestCase;

class CalculReportSanctionsTest extends TestCase
{
    public function test_excedent_est_reporte_sur_les_imports_suivants(): void
    {
        $resultat = (new CalculReportSanctions())->calculer([
            ['revenu' => 4000000, 'sanction' => 6000000],
            ['revenu' => 3000000, 'sanction' => 0],
        ]);
        $this->assertSame(-2000000, $resultat[0]['solde']);
        $this->assertSame(0, $resultat[0]['revenu_payable']);
        $this->assertSame(2000000, $resultat[1]['retenue']);
        $this->assertSame(1000000, $resultat[1]['revenu_payable']);
        $this->assertSame(0, $resultat[1]['dette_apres']);
    }

    public function test_dette_subsiste_si_le_revenu_suivant_est_insuffisant(): void
    {
        $resultat = (new CalculReportSanctions())->calculer([
            ['revenu' => 0, 'sanction' => 5000000],
            ['revenu' => 1000000, 'sanction' => 500000],
        ]);
        $this->assertSame(-4500000, $resultat[1]['solde']);
        $this->assertSame(0, $resultat[1]['revenu_payable']);
    }
}

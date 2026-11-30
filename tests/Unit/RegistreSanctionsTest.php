<?php

namespace Tests\Unit;

use App\Services\RegistreSanctions;
use PHPUnit\Framework\TestCase;

class RegistreSanctionsTest extends TestCase
{
    public function test_requete_annule_dabord_la_dette_puis_rembourse_les_retenues(): void
    {
        $journal = (new RegistreSanctions())->calculer([
            ['id' => 's1', 'type' => 'sanction', 'montant' => 6000000],
            ['id' => 'i1', 'type' => 'revenu', 'montant' => 4000000],
            ['id' => 'r1', 'type' => 'annulation', 'sanction_id' => 's1', 'montant' => 3000000],
            ['id' => 'i2', 'type' => 'revenu', 'montant' => 3000000],
        ]);
        $this->assertSame(2000000, $journal['operations'][1]['dette']);
        $this->assertSame(0, $journal['operations'][2]['dette']);
        $this->assertSame(1000000, $journal['operations'][2]['remboursement']);
        $this->assertSame(3000000, $journal['operations'][3]['payable']);
    }

    public function test_annulation_ne_peut_pas_depasser_la_sanction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new RegistreSanctions())->calculer([
            ['id' => 's1', 'type' => 'sanction', 'montant' => 100],
            ['id' => 'r1', 'type' => 'annulation', 'sanction_id' => 's1', 'montant' => 101],
        ]);
    }
}

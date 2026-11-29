<?php

namespace App\Exports;

use App\Services\DecompteHeuresEnseignant;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class HeuresRealiseesExport implements WithMultipleSheets
{
    public function __construct(private Collection $heures, private bool $inclureRecap = true)
    {
    }

    public function sheets(): array
    {
        $sheets = [new HeuresRealiseesDetailExport($this->heures)];
        if ($this->inclureRecap) { $sheets[] = new HeuresRealiseesRecapExport((new DecompteHeuresEnseignant())->totaux($this->heures)); }
        return $sheets;
    }
}

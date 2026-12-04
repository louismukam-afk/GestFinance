<!DOCTYPE html>
<html lang="fr"><head><meta charset="utf-8"><title>{{ $title }}</title>
<style>
@page { margin: 25px; } body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #171717; }
h1 { font-size: 16px; } h2 { font-size: 14px; margin: 20px 0 8px; page-break-before: always; page-break-after: avoid; } h3 { font-size: 12px; margin: 16px 0 6px; page-break-after: avoid; }
table { width:100%; border-collapse:collapse; margin-bottom:12px; } th,td { border:1px solid #777; padding:4px; vertical-align:top; }
th { background:#eee; } .montant { text-align:right; white-space:nowrap; } tr { page-break-inside:avoid; }
</style></head><body><h1>{{ $title }}</h1>
@include('Admin.EmploiTemps.rapport_paie_periode.table')
</body></html>

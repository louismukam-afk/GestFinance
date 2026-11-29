@extends('layouts.app')
@section('content')
<style>.synthese-table{width:100%;border-collapse:collapse}.synthese-table th,.synthese-table td{border:1px solid #aaa;padding:8px}@media print{.no-print,nav,.breadcrumb{display:none!important}}</style>
<div class="container"><div class="no-print"><a class="btn btn-default" href="{{ route('historique_enseignant.index', $data) }}">Retour</a> <a class="btn btn-primary" href="{{ route('historique_enseignant.synthese', $data + ['pdf' => 1]) }}">Telecharger PDF</a> <button class="btn btn-default" onclick="window.print()">Imprimer</button></div>
<h3>{{ $title }}</h3><p><strong>Enseignant :</strong> {{ $personnel->nom }}<br>Periode : {{ $data['date_debut'] ?? 'sans debut' }} au {{ $data['date_fin'] ?? 'sans fin' }}</p>
<p>Montants nets des bulletins, apres impots et frais lorsqu'ils sont valides. Les montants provisoires sont calcules avant frais. Les imports sont pris en entier lorsqu'ils chevauchent la periode.</p>
@include('Admin.EmploiTemps.historique_enseignant.table')</div>@endsection

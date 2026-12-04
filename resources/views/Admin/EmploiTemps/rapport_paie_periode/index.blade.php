@extends('layouts.app')
@section('content')
<div class="container-fluid">
    <h3 class="text-primary">{{ $title }}</h3>
    <a class="btn btn-default" href="{{ route('emploi_temps.index') }}">Ressources humaines</a>
    <form method="GET" class="form-inline" style="margin:20px 0">
        <label for="debut">Du</label>
        <input id="debut" name="date_debut" type="date" class="form-control" value="{{ $debut->format('Y-m-d') }}" required>
        <label for="fin">au</label>
        <input id="fin" name="date_fin" type="date" class="form-control" value="{{ $fin->format('Y-m-d') }}" required>
        <button class="btn btn-primary">Afficher</button>
        <a class="btn btn-danger" target="_blank" rel="noopener" href="{{ route('rapport_paie_periode.pdf', ['date_debut' => $debut->format('Y-m-d'), 'date_fin' => $fin->format('Y-m-d')]) }}">PDF imprimable</a>
    </form>
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    @include('Admin.EmploiTemps.rapport_paie_periode.table')
</div>
@endsection

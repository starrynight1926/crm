@extends('layouts.app')

@section('title', 'Luồng phụ trách')

@section('content')
    <livewire:leads.lead-flows :lead="$lead" />
@endsection

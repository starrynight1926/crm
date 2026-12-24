@extends('layouts.app')

@section('title', 'Lịch sử thao tác')

@section('content')
    <livewire:leads.lead-history :lead="$lead" />
@endsection

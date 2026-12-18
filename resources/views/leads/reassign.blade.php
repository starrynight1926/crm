@extends('layouts.app')

@section('title', 'Đổi người tiếp đón')

@section('content')
    <livewire:leads.lead-reassign :lead="$lead" />
@endsection

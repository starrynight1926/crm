@extends('layouts.app')

@section('title', 'Thiết lập')

@section('content')
    @include('partials.settings-menu', ['menu' => \App\Support\SettingsMenu::forApp(
        \App\Support\SettingsMenu::CRM,
        (string) config('services.booking.url'),
        'longevity-vn',
        fn (?array $perms) => $perms === null
            ? \App\Support\AdminScope::isSuperAdmin()
            : auth()->user()->hasAnyPermission($perms),
    )])
@endsection

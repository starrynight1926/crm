{{-- Các kho được chia về. Nhận $poolTargets từ PoolUnit::movableTargetsFor(). --}}
@if (auth()->user()->coversCompany())
    <option value="common">Kho công ty</option>
@endif
@foreach ($poolTargets->where('kind', 'branch') as $branch)
    <optgroup label="{{ $branch->name }}">
        @foreach ($poolTargets->filter(fn ($t) => str_starts_with($t->path, $branch->path)) as $t)
            <option value="{{ $t->id }}">{!! $t->kind === 'department' ? '&nbsp;&nbsp;&nbsp;&nbsp;' : '' !!}{{ $t->kind === 'branch' ? "Kho địa điểm {$t->name}" : $t->name }}</option>
        @endforeach
    </optgroup>
@endforeach

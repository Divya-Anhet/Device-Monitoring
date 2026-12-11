<div class="pt-4 pb-1">
    <p class="px-3 text-xs font-semibold uppercase tracking-wider text-slate-400">Master</p>
</div>

@foreach (['zones' => 'Zones', 'locations' => 'Locations'] as $resource => $label)
    @php($active = request()->routeIs('admin.masters.' . $resource))
    <a href="{{ route('admin.masters.' . $resource) }}"
        @if ($active) aria-current="page" @endif
        class="flex items-center gap-3 rounded-lg px-3 py-2 text-sm transition {{ $active ? 'bg-slate-800 font-semibold text-white' : 'text-slate-400 hover:bg-slate-800/50 hover:text-white' }}">
        <svg class="h-5 w-5 shrink-0 {{ $active ? 'text-indigo-400' : 'text-slate-400' }}" viewBox="0 0 24 24"
            fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            @if ($resource === 'zones')
                <path d="m3 6 6-3 6 3 6-3v15l-6 3-6-3-6 3V6Z M9 3v15 M15 6v15" />
            @else
                <path d="M20 10c0 5-8 11-8 11s-8-6-8-11a8 8 0 1 1 16 0Z" />
                <circle cx="12" cy="10" r="2.5" />
            @endif
        </svg>
        {{ $label }}
    </a>
@endforeach

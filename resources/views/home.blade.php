<x-layouts.app title="Device Monitoring">
    <main class="mx-auto flex min-h-screen max-w-2xl flex-col justify-center px-6 py-16">
        <h1 class="text-3xl font-semibold tracking-tight text-slate-900">Device Monitoring</h1>

        <p class="mt-3 text-slate-600">
            Laravel application scaffold with Blade, Tailwind CSS and Alpine.js.
        </p>

        <div
            class="mt-10 rounded-xl border border-slate-200 bg-white p-6 shadow-sm"
            x-data="{ expanded: false }"
        >
            <h2 class="text-sm font-semibold uppercase tracking-wide text-slate-500">Stack status</h2>

            <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-slate-500">PHP</dt>
                    <dd class="font-medium text-slate-900">{{ PHP_VERSION }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Laravel</dt>
                    <dd class="font-medium text-slate-900">{{ app()->version() }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Database</dt>
                    <dd class="font-medium text-slate-900">{{ config('database.default') }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Environment</dt>
                    <dd class="font-medium text-slate-900">{{ app()->environment() }}</dd>
                </div>
            </dl>

            <button
                type="button"
                class="mt-6 inline-flex items-center rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white transition hover:bg-slate-700"
                @click="expanded = !expanded"
                x-text="expanded ? 'Hide details' : 'Show details'"
            >
                Show details
            </button>

            <a
                href="{{ route('admin.login') }}"
                class="mt-6 ml-3 inline-flex items-center gap-1.5 rounded-md bg-indigo-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-indigo-500"
            >
                Super Admin Portal &rarr;
            </a>

            <p
                class="mt-4 text-sm text-slate-600"
                x-show="expanded"
                x-transition
                x-cloak
            >
                Alpine.js is compiled and running.
            </p>
        </div>
    </main>
</x-layouts.app>

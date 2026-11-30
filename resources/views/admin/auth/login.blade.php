<x-layouts.app :title="'Admin Login - ' . config('app.name')">
    <div class="min-h-screen flex flex-col justify-center py-12 sm:px-6 lg:px-8 bg-slate-900">
        <div class="sm:mx-auto sm:w-full sm:max-w-md">
            <div class="flex justify-center">
                <div class="flex h-14 w-14 items-center justify-center rounded-2xl bg-indigo-600 text-white shadow-lg shadow-indigo-600/30 ring-1 ring-white/20">
                    <svg class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 17.25v1.007a3 3 0 01-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0115 18.257V17.25m6-12V15a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 15V5.25m18 0A2.25 2.25 0 0018.75 3H5.25A2.25 2.25 0 003 5.25m18 0H3" />
                    </svg>
                </div>
            </div>
            <h2 class="mt-6 text-center text-2xl font-bold tracking-tight text-white">
                Super Admin Portal
            </h2>
            <p class="mt-2 text-center text-sm text-slate-400">
                Device Monitoring & Compliance Infrastructure
            </p>
        </div>

        <div class="mt-8 sm:mx-auto sm:w-full sm:max-w-md px-4 sm:px-0">
            <div class="rounded-2xl bg-slate-800/90 border border-slate-700/80 p-8 shadow-xl backdrop-blur-sm sm:px-10">
                <!-- Status Message -->
                @if (session('status'))
                    <div class="mb-6 rounded-lg bg-emerald-500/10 border border-emerald-500/30 p-4">
                        <div class="flex items-center gap-2.5">
                            <svg class="h-5 w-5 text-emerald-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                            </svg>
                            <p class="text-sm font-medium text-emerald-300">{{ session('status') }}</p>
                        </div>
                    </div>
                @endif

                <!-- Validation Errors Alert -->
                @if ($errors->any())
                    <div class="mb-6 rounded-lg bg-rose-500/10 border border-rose-500/30 p-4">
                        <div class="flex items-start gap-2.5">
                            <svg class="h-5 w-5 text-rose-400 shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                            </svg>
                            <div class="text-sm text-rose-300">
                                <p class="font-semibold">Authentication failed</p>
                                <ul class="mt-1 list-disc list-inside space-y-1 text-xs">
                                    @foreach ($errors->all() as $error)
                                        <li>{{ $error }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        </div>
                    </div>
                @endif

                <form class="space-y-6" action="{{ route('admin.login.submit') }}" method="POST">
                    @csrf

                    <div>
                        <label for="email" class="block text-sm font-medium text-slate-200">
                            Email address
                        </label>
                        <div class="mt-2">
                            <input
                                id="email"
                                name="email"
                                type="email"
                                autocomplete="email"
                                required
                                value="{{ old('email') }}"
                                placeholder="admin@example.com"
                                class="block w-full rounded-lg border-0 bg-slate-900/80 px-3.5 py-2.5 text-white shadow-xs ring-1 ring-inset ring-slate-700 placeholder:text-slate-500 focus:ring-2 focus:ring-inset focus:ring-indigo-500 text-sm sm:leading-6"
                            >
                        </div>
                    </div>

                    <div x-data="{ showPassword: false }">
                        <div class="flex items-center justify-between">
                            <label for="password" class="block text-sm font-medium text-slate-200">
                                Password
                            </label>
                            <button
                                type="button"
                                @click="showPassword = !showPassword"
                                class="text-xs text-slate-400 hover:text-slate-200 focus:outline-none"
                                x-text="showPassword ? 'Hide password' : 'Show password'"
                            ></button>
                        </div>
                        <div class="mt-2 relative">
                            <input
                                id="password"
                                name="password"
                                :type="showPassword ? 'text' : 'password'"
                                autocomplete="current-password"
                                required
                                placeholder="••••••••"
                                class="block w-full rounded-lg border-0 bg-slate-900/80 px-3.5 py-2.5 text-white shadow-xs ring-1 ring-inset ring-slate-700 placeholder:text-slate-500 focus:ring-2 focus:ring-inset focus:ring-indigo-500 text-sm sm:leading-6"
                            >
                        </div>
                    </div>

                    <div class="flex items-center justify-between">
                        <div class="flex items-center">
                            <input
                                id="remember"
                                name="remember"
                                type="checkbox"
                                value="1"
                                {{ old('remember') ? 'checked' : '' }}
                                class="h-4 w-4 rounded border-slate-700 bg-slate-900 text-indigo-600 focus:ring-indigo-500"
                            >
                            <label for="remember" class="ml-2 block text-sm text-slate-300">
                                Remember this device
                            </label>
                        </div>
                    </div>

                    <div>
                        <button
                            type="submit"
                            class="flex w-full justify-center items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 transition"
                        >
                            <svg class="h-4 w-4 text-indigo-200" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z" />
                            </svg>
                            Sign In to Admin Portal
                        </button>
                    </div>
                </form>

                <div class="mt-8 border-t border-slate-700/80 pt-6 text-center">
                    <p class="text-xs text-slate-400">
                        Restricted access. Internal administrative personnel only.
                    </p>
                </div>
            </div>
        </div>
    </div>
</x-layouts.app>

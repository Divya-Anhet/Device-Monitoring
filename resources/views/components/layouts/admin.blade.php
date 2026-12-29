<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full bg-slate-50">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ $title ?? 'Admin Portal - ' . config('app.name') }}</title>

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="h-full overflow-hidden text-slate-900 antialiased" x-data="{ sidebarOpen: false, profileDropdownOpen: false }">
        <div class="h-screen overflow-hidden flex">
            <!-- Mobile sidebar backdrop -->
            <div
                x-show="sidebarOpen"
                x-transition:enter="transition-opacity ease-linear duration-300"
                x-transition:enter-start="opacity-0"
                x-transition:enter-end="opacity-100"
                x-transition:leave="transition-opacity ease-linear duration-300"
                x-transition:leave-start="opacity-100"
                x-transition:leave-end="opacity-0"
                class="fixed inset-0 z-40 bg-slate-950/50 backdrop-blur-xs lg:hidden"
                @click="sidebarOpen = false"
                x-cloak
            ></div>

            <!-- Mobile sidebar drawer -->
            <div
                x-show="sidebarOpen"
                x-transition:enter="transition ease-in-out duration-300 transform"
                x-transition:enter-start="-translate-x-full"
                x-transition:enter-end="translate-x-0"
                x-transition:leave="transition ease-in-out duration-300 transform"
                x-transition:leave-start="translate-x-0"
                x-transition:leave-end="-translate-x-full"
                class="fixed inset-y-0 left-0 z-50 flex w-72 flex-col bg-slate-900 text-white lg:hidden"
                x-cloak
            >
                <div class="flex h-16 shrink-0 items-center justify-between px-6 border-b border-slate-800">
                    <div class="flex items-center gap-3">
                        <div class="flex h-9 w-9 items-center justify-center rounded-lg bg-indigo-600 text-white shadow-sm">
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 17.25v1.007a3 3 0 01-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0115 18.257V17.25m6-12V15a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 15V5.25m18 0A2.25 2.25 0 0018.75 3H5.25A2.25 2.25 0 003 5.25m18 0H3" />
                            </svg>
                        </div>
                        <div>
                            <span class="text-sm font-bold tracking-tight text-white block">Device Monitoring</span>
                            <span class="text-xs text-slate-400 block">Super Admin Portal</span>
                        </div>
                    </div>
                    <button type="button" @click="sidebarOpen = false" class="text-slate-400 hover:text-white">
                        <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <div class="flex flex-1 flex-col justify-between overflow-y-auto px-4 py-4">
                    <nav class="space-y-1">
                        <a href="{{ route('admin.dashboard') }}" class="flex items-center gap-3 rounded-lg {{ request()->routeIs('admin.dashboard*') ? 'bg-slate-800 text-white font-semibold shadow-xs' : 'text-slate-400 hover:bg-slate-800/50 hover:text-white' }} px-3 py-2.5 text-sm transition">
                            <svg class="h-5 w-5 {{ request()->routeIs('admin.dashboard*') ? 'text-indigo-400' : 'text-slate-400' }}" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 016 3.75h2.25A2.25 2.25 0 0110.5 6v2.25a2.25 2.25 0 01-2.25 2.25H6a2.25 2.25 0 01-2.25-2.25V6zM3.75 15.75A2.25 2.25 0 016 13.5h2.25a2.25 2.25 0 012.25 2.25V18a2.25 2.25 0 01-2.25 2.25H6A2.25 2.25 0 013.75 18v-2.25zM13.5 6a2.25 2.25 0 012.25-2.25H18A2.25 2.25 0 0120.25 6v2.25A2.25 2.25 0 0118 10.5h-2.25a2.25 2.25 0 01-2.25-2.25V6zM13.5 15.75a2.25 2.25 0 012.25-2.25H18a2.25 2.25 0 012.25 2.25V18A2.25 2.25 0 0118 20.25h-2.25A2.25 2.25 0 0113.5 18v-2.25z" />
                            </svg>
                            Dashboard
                        </a>

                        <div class="pt-4 pb-1">
                            <p class="px-3 text-xs font-semibold uppercase tracking-wider text-slate-400">Monitoring Modules</p>
                        </div>

                        <a href="{{ route('admin.devices.index') }}" class="flex items-center justify-between rounded-lg {{ request()->routeIs('admin.devices*') ? 'bg-slate-800 text-white font-semibold shadow-xs' : 'text-slate-400 hover:bg-slate-800/50 hover:text-white' }} px-3 py-2 text-sm transition">
                            <span class="flex items-center gap-3">
                                <svg class="h-5 w-5 {{ request()->routeIs('admin.devices*') ? 'text-indigo-400' : 'text-slate-400' }}" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" />
                                </svg>
                                Devices
                            </span>
                        </a>

                        <a href="{{ route('admin.employees.index') }}" class="flex items-center justify-between rounded-lg {{ request()->routeIs('admin.employees*') ? 'bg-slate-800 text-white font-semibold shadow-xs' : 'text-slate-400 hover:bg-slate-800/50 hover:text-white' }} px-3 py-2 text-sm transition">
                            <span class="flex items-center gap-3">
                                <svg class="h-5 w-5 {{ request()->routeIs('admin.employees*') ? 'text-indigo-400' : 'text-slate-400' }}" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z" />
                                </svg>
                                Employees
                            </span>
                        </a>

                        <x-admin.master-navigation />

                        <div class="pt-4 pb-1">
                            <p class="px-3 text-xs font-semibold uppercase tracking-wider text-slate-400">Reports & Governance</p>
                        </div>

                        <!-- Reports Links Mobile -->
                        <div class="space-y-1">
                            <a href="{{ route('admin.reports.login-logout') }}" class="flex items-center gap-3 rounded-lg {{ request()->routeIs('admin.reports.login-logout') ? 'bg-slate-800 text-white font-semibold' : 'text-slate-400 hover:bg-slate-800/50 hover:text-white' }} px-3 py-2 text-sm transition">
                                <span class="h-2 w-2 rounded-full bg-indigo-400"></span>
                                Login / Logout Report
                            </a>
                            <a href="{{ route('admin.reports.app-usage') }}" class="flex items-center gap-3 rounded-lg {{ request()->routeIs('admin.reports.app-usage') ? 'bg-slate-800 text-white font-semibold' : 'text-slate-400 hover:bg-slate-800/50 hover:text-white' }} px-3 py-2 text-sm transition">
                                <span class="h-2 w-2 rounded-full bg-emerald-400"></span>
                                App Usage Report
                            </a>
                            <a href="{{ route('admin.reports.online-offline') }}" class="flex items-center gap-3 rounded-lg {{ request()->routeIs('admin.reports.online-offline') ? 'bg-slate-800 text-white font-semibold' : 'text-slate-400 hover:bg-slate-800/50 hover:text-white' }} px-3 py-2 text-sm transition">
                                <span class="h-2 w-2 rounded-full bg-amber-400"></span>
                                Online / Offline History
                            </a>
                            <a href="{{ route('admin.reports.command-history') }}" class="flex items-center gap-3 rounded-lg {{ request()->routeIs('admin.reports.command-history') ? 'bg-slate-800 text-white font-semibold' : 'text-slate-400 hover:bg-slate-800/50 hover:text-white' }} px-3 py-2 text-sm transition">
                                <span class="h-2 w-2 rounded-full bg-rose-400"></span>
                                Command History
                            </a>
                            <a href="{{ route('admin.reports.screen-sessions') }}" class="flex items-center gap-3 rounded-lg {{ request()->routeIs('admin.reports.screen-sessions') ? 'bg-slate-800 text-white font-semibold' : 'text-slate-400 hover:bg-slate-800/50 hover:text-white' }} px-3 py-2 text-sm transition">
                                <span class="h-2 w-2 rounded-full bg-sky-400"></span>
                                Screen Sessions
                            </a>
                            <a href="{{ route('admin.reports.remote-sessions') }}" class="flex items-center gap-3 rounded-lg {{ request()->routeIs('admin.reports.remote-sessions') ? 'bg-slate-800 text-white font-semibold' : 'text-slate-400 hover:bg-slate-800/50 hover:text-white' }} px-3 py-2 text-sm transition">
                                <span class="h-2 w-2 rounded-full bg-violet-400"></span>
                                Remote Control
                            </a>
                            <a href="{{ route('admin.reports.consents') }}" class="flex items-center gap-3 rounded-lg {{ request()->routeIs('admin.reports.consents') ? 'bg-slate-800 text-white font-semibold' : 'text-slate-400 hover:bg-slate-800/50 hover:text-white' }} px-3 py-2 text-sm transition">
                                <span class="h-2 w-2 rounded-full bg-emerald-400"></span>
                                Consents
                            </a>
                            <a href="{{ route('admin.reports.tamper-alerts') }}" class="flex items-center gap-3 rounded-lg {{ request()->routeIs('admin.reports.tamper-alerts') ? 'bg-slate-800 text-white font-semibold' : 'text-slate-400 hover:bg-slate-800/50 hover:text-white' }} px-3 py-2 text-sm transition">
                                <span class="h-2 w-2 rounded-full bg-amber-400"></span>
                                Tamper Alerts
                            </a>
                            <a href="{{ route('admin.reports.android-compliance') }}" class="flex items-center gap-3 rounded-lg {{ request()->routeIs('admin.reports.android-compliance') ? 'bg-slate-800 text-white font-semibold' : 'text-slate-400 hover:bg-slate-800/50 hover:text-white' }} px-3 py-2 text-sm transition">
                                <span class="h-2 w-2 rounded-full bg-teal-400"></span>
                                Android Compliance
                            </a>
                            <a href="{{ route('admin.reports.android-kiosk-audit') }}" class="flex items-center gap-3 rounded-lg {{ request()->routeIs('admin.reports.android-kiosk-audit') ? 'bg-slate-800 text-white font-semibold' : 'text-slate-400 hover:bg-slate-800/50 hover:text-white' }} px-3 py-2 text-sm transition">
                                <span class="h-2 w-2 rounded-full bg-sky-400"></span>
                                Kiosk Audit
                            </a>
                        </div>

                        <a href="{{ route('admin.audit-logs.index') }}" class="flex items-center justify-between rounded-lg {{ request()->routeIs('admin.audit-logs*') ? 'bg-slate-800 text-white font-semibold shadow-xs' : 'text-slate-400 hover:bg-slate-800/50 hover:text-white' }} px-3 py-2 text-sm transition">
                            <span class="flex items-center gap-3">
                                <svg class="h-5 w-5 {{ request()->routeIs('admin.audit-logs*') ? 'text-indigo-400' : 'text-slate-400' }}" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                </svg>
                                Audit Logs
                            </span>
                        </a>
                    </nav>

                    <div class="border-t border-slate-800 pt-4">
                        <div class="flex items-center gap-3 px-3 py-2">
                            <div class="flex h-9 w-9 items-center justify-center rounded-full bg-indigo-500/20 text-indigo-300 font-semibold text-sm border border-indigo-500/30">
                                {{ strtoupper(substr(auth()->user()->name ?? 'A', 0, 1)) }}
                            </div>
                            <div class="overflow-hidden">
                                <p class="text-sm font-medium text-white truncate">{{ auth()->user()->name }}</p>
                                <p class="text-xs text-slate-400 truncate">{{ auth()->user()->email }}</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Desktop Static Sidebar -->
            <aside class="hidden lg:flex lg:w-72 lg:h-full lg:flex-col lg:shrink-0 bg-slate-900 border-r border-slate-800 text-white">
                <div class="flex h-16 shrink-0 items-center gap-3 px-6 border-b border-slate-800">
                    <div class="flex h-10 w-10 items-center justify-center rounded-lg bg-indigo-600 text-white shadow-sm ring-1 ring-white/10">
                        <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 17.25v1.007a3 3 0 01-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0115 18.257V17.25m6-12V15a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 15V5.25m18 0A2.25 2.25 0 0018.75 3H5.25A2.25 2.25 0 003 5.25m18 0H3" />
                        </svg>
                    </div>
                    <div>
                        <span class="text-base font-bold tracking-tight text-white block">Device Monitoring</span>
                        <div class="flex items-center gap-1.5">
                            <span class="h-1.5 w-1.5 rounded-full bg-emerald-400"></span>
                            <span class="text-xs text-slate-400 font-medium">Super Admin Portal</span>
                        </div>
                    </div>
                </div>

                <div class="flex flex-1 flex-col justify-between overflow-y-auto px-4 py-5">
                    <nav class="space-y-1.5">
                        <a href="{{ route('admin.dashboard') }}" class="flex items-center gap-3 rounded-lg {{ request()->routeIs('admin.dashboard*') ? 'bg-indigo-600/10 px-3.5 py-2.5 text-sm font-semibold text-indigo-400 border border-indigo-500/20 shadow-xs' : 'px-3.5 py-2.5 text-sm font-medium text-slate-400 hover:bg-slate-800/40 hover:text-slate-200 transition' }}">
                            <svg class="h-5 w-5 {{ request()->routeIs('admin.dashboard*') ? 'text-indigo-400' : 'text-slate-400' }}" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 016 3.75h2.25A2.25 2.25 0 0110.5 6v2.25a2.25 2.25 0 01-2.25 2.25H6a2.25 2.25 0 01-2.25-2.25V6zM3.75 15.75A2.25 2.25 0 016 13.5h2.25a2.25 2.25 0 012.25 2.25V18a2.25 2.25 0 01-2.25 2.25H6A2.25 2.25 0 013.75 18v-2.25zM13.5 6a2.25 2.25 0 012.25-2.25H18A2.25 2.25 0 0120.25 6v2.25A2.25 2.25 0 0118 10.5h-2.25a2.25 2.25 0 01-2.25-2.25V6zM13.5 15.75a2.25 2.25 0 012.25-2.25H18a2.25 2.25 0 012.25 2.25V18A2.25 2.25 0 0118 20.25h-2.25A2.25 2.25 0 0113.5 18v-2.25z" />
                            </svg>
                            Dashboard
                        </a>

                        <div class="pt-6 pb-2">
                            <p class="px-3.5 text-xs font-semibold uppercase tracking-wider text-slate-400">Monitoring Modules</p>
                        </div>

                        <a href="{{ route('admin.devices.index') }}" class="flex items-center justify-between rounded-lg {{ request()->routeIs('admin.devices*') ? 'bg-indigo-600/10 px-3.5 py-2.5 text-sm font-semibold text-indigo-400 border border-indigo-500/20 shadow-xs' : 'px-3.5 py-2.5 text-sm font-medium text-slate-400 hover:bg-slate-800/40 hover:text-slate-200 transition' }}">
                            <span class="flex items-center gap-3">
                                <svg class="h-5 w-5 {{ request()->routeIs('admin.devices*') ? 'text-indigo-400' : 'text-slate-400' }}" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" />
                                </svg>
                                Devices
                            </span>
                        </a>

                        <a href="{{ route('admin.employees.index') }}" class="flex items-center justify-between rounded-lg {{ request()->routeIs('admin.employees*') ? 'bg-indigo-600/10 px-3.5 py-2.5 text-sm font-semibold text-indigo-400 border border-indigo-500/20 shadow-xs' : 'px-3.5 py-2.5 text-sm font-medium text-slate-400 hover:bg-slate-800/40 hover:text-slate-200 transition' }}">
                            <span class="flex items-center gap-3">
                                <svg class="h-5 w-5 {{ request()->routeIs('admin.employees*') ? 'text-indigo-400' : 'text-slate-400' }}" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z" />
                                </svg>
                                Employees
                            </span>
                        </a>

                        <x-admin.master-navigation />

                        <div class="pt-5 pb-2">
                            <p class="px-3.5 text-xs font-semibold uppercase tracking-wider text-slate-400">Reports & Governance</p>
                        </div>

                        <div x-data="{ reportsOpen: {{ request()->routeIs('admin.reports*') ? 'true' : 'false' }} }" class="space-y-1">
                            <button @click="reportsOpen = !reportsOpen" type="button" class="w-full flex items-center justify-between rounded-lg {{ request()->routeIs('admin.reports*') ? 'bg-indigo-600/10 text-indigo-400 font-semibold' : 'text-slate-400 hover:bg-slate-800/40 hover:text-slate-200' }} px-3.5 py-2 text-sm transition">
                                <span class="flex items-center gap-3">
                                    <svg class="h-5 w-5 {{ request()->routeIs('admin.reports*') ? 'text-indigo-400' : 'text-slate-400' }}" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z" />
                                    </svg>
                                    Reports
                                </span>
                                <svg class="h-4 w-4 transform transition-transform duration-200" :class="{ 'rotate-90': reportsOpen }" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                </svg>
                            </button>
                            <div x-show="reportsOpen" x-cloak class="pl-8 pr-2 space-y-1 pt-1">
                                <a href="{{ route('admin.reports.login-logout') }}" class="block rounded-md px-3 py-1.5 text-xs {{ request()->routeIs('admin.reports.login-logout') ? 'text-white font-semibold bg-slate-800' : 'text-slate-400 hover:text-white hover:bg-slate-800/50' }} transition">
                                    Login / Logout
                                </a>
                                <a href="{{ route('admin.reports.app-usage') }}" class="block rounded-md px-3 py-1.5 text-xs {{ request()->routeIs('admin.reports.app-usage') ? 'text-white font-semibold bg-slate-800' : 'text-slate-400 hover:text-white hover:bg-slate-800/50' }} transition">
                                    App Usage
                                </a>
                                <a href="{{ route('admin.reports.online-offline') }}" class="block rounded-md px-3 py-1.5 text-xs {{ request()->routeIs('admin.reports.online-offline') ? 'text-white font-semibold bg-slate-800' : 'text-slate-400 hover:text-white hover:bg-slate-800/50' }} transition">
                                    Online / Offline
                                </a>
                                <a href="{{ route('admin.reports.command-history') }}" class="block rounded-md px-3 py-1.5 text-xs {{ request()->routeIs('admin.reports.command-history') ? 'text-white font-semibold bg-slate-800' : 'text-slate-400 hover:text-white hover:bg-slate-800/50' }} transition">
                                    Command History
                                </a>
                                <a href="{{ route('admin.reports.screen-sessions') }}" class="block rounded-md px-3 py-1.5 text-xs {{ request()->routeIs('admin.reports.screen-sessions') ? 'text-white font-semibold bg-slate-800' : 'text-slate-400 hover:text-white hover:bg-slate-800/50' }} transition">
                                    Screen Sessions
                                </a>
                                <a href="{{ route('admin.reports.remote-sessions') }}" class="block rounded-md px-3 py-1.5 text-xs {{ request()->routeIs('admin.reports.remote-sessions') ? 'text-white font-semibold bg-slate-800' : 'text-slate-400 hover:text-white hover:bg-slate-800/50' }} transition">
                                    Remote Control
                                </a>
                                <a href="{{ route('admin.reports.consents') }}" class="block rounded-md px-3 py-1.5 text-xs {{ request()->routeIs('admin.reports.consents') ? 'text-white font-semibold bg-slate-800' : 'text-slate-400 hover:text-white hover:bg-slate-800/50' }} transition">
                                    Consents
                                </a>
                                <a href="{{ route('admin.reports.tamper-alerts') }}" class="block rounded-md px-3 py-1.5 text-xs {{ request()->routeIs('admin.reports.tamper-alerts') ? 'text-white font-semibold bg-slate-800' : 'text-slate-400 hover:text-white hover:bg-slate-800/50' }} transition">
                                    Tamper Alerts
                                </a>
                                <a href="{{ route('admin.reports.android-compliance') }}" class="block rounded-md px-3 py-1.5 text-xs {{ request()->routeIs('admin.reports.android-compliance') ? 'text-white font-semibold bg-slate-800' : 'text-slate-400 hover:text-white hover:bg-slate-800/50' }} transition">
                                    Android Compliance
                                </a>
                                <a href="{{ route('admin.reports.android-kiosk-audit') }}" class="block rounded-md px-3 py-1.5 text-xs {{ request()->routeIs('admin.reports.android-kiosk-audit') ? 'text-white font-semibold bg-slate-800' : 'text-slate-400 hover:text-white hover:bg-slate-800/50' }} transition">
                                    Kiosk Audit
                                </a>
                            </div>
                        </div>

                        <a href="{{ route('admin.audit-logs.index') }}" class="flex items-center justify-between rounded-lg {{ request()->routeIs('admin.audit-logs*') ? 'bg-indigo-600/10 px-3.5 py-2.5 text-sm font-semibold text-indigo-400 border border-indigo-500/20 shadow-xs' : 'px-3.5 py-2.5 text-sm font-medium text-slate-400 hover:bg-slate-800/40 hover:text-slate-200 transition' }}">
                            <span class="flex items-center gap-3">
                                <svg class="h-5 w-5 {{ request()->routeIs('admin.audit-logs*') ? 'text-indigo-400' : 'text-slate-400' }}" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                </svg>
                                Audit Logs
                            </span>
                        </a>

                        <a href="{{ route('admin.website-management.index') }}" class="flex items-center rounded-lg px-3.5 py-2.5 text-sm font-medium {{ request()->routeIs('admin.website-management.*') ? 'bg-indigo-600/10 text-indigo-400' : 'text-slate-400 hover:bg-slate-800/40 hover:text-slate-200' }}">
                            Website Management
                        </a>
                        <a href="{{ route('admin.emm.index') }}" class="flex items-center justify-between rounded-lg {{ request()->routeIs('admin.emm*') ? 'bg-indigo-600/10 px-3.5 py-2.5 text-sm font-semibold text-indigo-400 border border-indigo-500/20 shadow-xs' : 'px-3.5 py-2.5 text-sm font-medium text-slate-400 hover:bg-slate-800/40 hover:text-slate-200 transition' }}">
                            <span class="flex items-center gap-3">
                                <svg class="h-5 w-5 {{ request()->routeIs('admin.emm*') ? 'text-indigo-400' : 'text-slate-400' }}" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z" />
                                </svg>
                                Android EMM
                            </span>
                        </a>
                    </nav>

                    <div class="border-t border-slate-800 pt-4">
                        <div class="flex items-center gap-3 rounded-lg bg-slate-800/60 p-3 border border-slate-700/50">
                            <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-indigo-600 text-white font-semibold text-sm">
                                {{ strtoupper(substr(auth()->user()->name ?? 'A', 0, 1)) }}
                            </div>
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-medium text-white truncate">{{ auth()->user()->name }}</p>
                                <span class="inline-flex items-center rounded-md bg-indigo-400/10 px-1.5 py-0.5 text-xs font-medium text-indigo-400 ring-1 ring-inset ring-indigo-400/30">
                                    Super Admin
                                </span>
                            </div>
                        </div>
                    </div>
                </div>
            </aside>

            <!-- Main Content Area -->
            <div class="flex flex-1 flex-col overflow-hidden">
                <!-- Top Header Navigation -->
                <header class="flex h-16 shrink-0 items-center justify-between border-b border-slate-200 bg-white px-4 sm:px-6 lg:px-8">
                    <div class="flex items-center gap-4">
                        <button
                            type="button"
                            @click="sidebarOpen = true"
                            class="inline-flex h-10 w-10 items-center justify-center rounded-lg text-slate-600 hover:bg-slate-100 hover:text-slate-900 lg:hidden focus:outline-none"
                            aria-label="Open sidebar"
                        >
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5" />
                            </svg>
                        </button>
                    </div>

                    <div class="flex items-center gap-4">
                        <!-- User Profile Dropdown -->
                        <div class="relative" x-data="{ open: false }" @click.outside="open = false">
                            <button
                                type="button"
                                @click="open = !open"
                                class="flex items-center gap-3 rounded-lg p-1.5 text-left text-sm hover:bg-slate-100 focus:outline-none"
                                aria-expanded="false"
                            >
                                <div class="flex h-8 w-8 items-center justify-center rounded-full bg-slate-900 text-white font-medium text-xs">
                                    {{ strtoupper(substr(auth()->user()->name ?? 'A', 0, 1)) }}
                                </div>
                                <span class="hidden md:flex md:items-center md:gap-1 text-sm font-medium text-slate-700">
                                    {{ auth()->user()->name }}
                                    <svg class="h-4 w-4 text-slate-400" viewBox="0 0 20 20" fill="currentColor">
                                        <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.168l3.71-3.938a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd" />
                                    </svg>
                                </span>
                            </button>

                            <!-- Dropdown Menu -->
                            <div
                                x-show="open"
                                x-transition:enter="transition ease-out duration-100"
                                x-transition:enter-start="transform opacity-0 scale-95"
                                x-transition:enter-end="transform opacity-100 scale-100"
                                x-transition:leave="transition ease-in duration-75"
                                x-transition:leave-start="transform opacity-100 scale-100"
                                x-transition:leave-end="transform opacity-0 scale-95"
                                class="absolute right-0 z-50 mt-2 w-56 origin-top-right rounded-xl bg-white p-1.5 shadow-lg ring-1 ring-slate-900/10 focus:outline-none"
                                x-cloak
                            >
                                <div class="px-3 py-2 border-b border-slate-100">
                                    <p class="text-xs font-semibold uppercase tracking-wider text-slate-400">Signed in as</p>
                                    <p class="text-sm font-medium text-slate-900 truncate">{{ auth()->user()->email }}</p>
                                </div>
                                <div class="py-1">
                                    <form method="POST" action="{{ route('admin.logout') }}">
                                        @csrf
                                        <button
                                            type="submit"
                                            class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-sm text-rose-600 hover:bg-rose-50 transition"
                                        >
                                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
                                            </svg>
                                            Sign out
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </header>

                <!-- Notifications & Flash messages -->
                @if (session('status'))
                    <div class="mx-4 sm:mx-6 lg:mx-8 mt-4 rounded-lg bg-emerald-50 p-4 border border-emerald-200">
                        <div class="flex items-center gap-3">
                            <svg class="h-5 w-5 text-emerald-500" viewBox="0 0 20 20" fill="currentColor">
                                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.857-9.809a.75.75 0 00-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 10-1.06 1.061l2.5 2.5a.75.75 0 001.137-.089l4-5.5z" clip-rule="evenodd" />
                            </svg>
                            <p class="text-sm font-medium text-emerald-800">{{ session('status') }}</p>
                        </div>
                    </div>
                @endif

                @if (session('error'))
                    <div class="mx-4 sm:mx-6 lg:mx-8 mt-4 rounded-lg bg-rose-50 p-4 border border-rose-200">
                        <div class="flex items-center gap-3">
                            <svg class="h-5 w-5 text-rose-500" viewBox="0 0 20 20" fill="currentColor">
                                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.28 7.22a.75.75 0 00-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 101.06 1.06L10 11.06l1.72 1.72a.75.75 0 101.06-1.06L11.06 10l1.72-1.72a.75.75 0 00-1.06-1.06L10 8.94 8.28 7.22z" clip-rule="evenodd" />
                            </svg>
                            <p class="text-sm font-medium text-rose-800">{{ session('error') }}</p>
                        </div>
                    </div>
                @endif

                <!-- Main Scrollable Content -->
                <main class="flex-1 overflow-y-auto p-4 sm:p-6 lg:p-8">
                    {{ $slot }}
                </main>
            </div>
        </div>
    </body>
</html>

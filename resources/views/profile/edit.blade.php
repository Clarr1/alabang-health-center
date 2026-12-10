<x-app-layout>
    <x-slot name="title">My Profile</x-slot>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Profile') }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            <div class="min-w-0">
                <div class="max-w-xl">
                    @include('profile.partials.update-profile-information-form')
                </div>
            </div>

            <div class="min-w-0">
                <div class="max-w-xl">
                    @include('profile.partials.update-password-form')
                </div>
            </div>

            @can('professional-information-manage')
                <div class="min-w-0">
                    <div class="max-w-xl">
                        @include('profile.partials.professional-information-form')
                    </div>
                </div>
            @endcan

            <div class="min-w-0">
                <div class="max-w-xl">
                    <h2 class="text-lg font-semibold">Account access</h2><p class="mt-2 text-sm text-gray-600">To close your account, ask an administrator to deactivate it. Clinical authorship and history are retained.</p>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>

<section class="patient-card" aria-labelledby="professional-information-title">
    <h2 id="professional-information-title" class="text-lg font-medium">Professional Information</h2>
    <p class="mt-2 text-sm text-muted">Optional title and credentials for Digital Prescriptions. Only Admin-approved information appears on new prescriptions. Changes require another review.</p>
    <p class="mt-3 text-sm" role="status">Verification status: <strong>{{ ucfirst($user->professional_status) }}</strong></p>
    @if ($user->professional_reviewed_at)
        <p class="mt-1 text-xs text-muted">Reviewed {{ $user->professional_reviewed_at->timezone('Asia/Manila')->format('d M Y, g:i A') }}.</p>
    @endif
    @foreach ($user->notifications()->where('type', \App\Notifications\ProfessionalInformationReviewed::class)->latest()->limit(5)->get() as $notification)
        <p role="status" class="mt-3 rounded-lg bg-blush p-3 text-sm">{{ $notification->data['message'] }} <span class="text-xs text-muted">{{ $notification->created_at->timezone('Asia/Manila')->format('d M Y, g:i A') }} — {{ $notification->data['title'] ?: 'No title' }} / {{ $notification->data['credentials'] ?: 'No credentials' }}</span></p>
    @endforeach
    <form method="post" action="{{ route('profile.professional-information.update') }}" class="mt-6 space-y-5">
        @csrf
        @method('patch')
        <div>
            <x-input-label for="professional_title" value="Professional Title (optional)" />
            <x-text-input id="professional_title" name="professional_title" type="text" class="mt-1 block w-full" :value="old('professional_title', $user->professional_title)" maxlength="50" placeholder="e.g. Dr." aria-describedby="professional-title-help" />
            <p id="professional-title-help" class="mt-1 text-xs text-muted">Prefix before your name. Leave blank if not applicable.</p>
            <x-input-error :messages="$errors->get('professional_title')" class="mt-2" />
        </div>
        <div>
            <x-input-label for="professional_credentials" value="Professional Credentials (optional)" />
            <x-text-input id="professional_credentials" name="professional_credentials" type="text" class="mt-1 block w-full" :value="old('professional_credentials', $user->professional_credentials)" maxlength="100" placeholder="e.g. MD" aria-describedby="professional-credentials-help" />
            <p id="professional-credentials-help" class="mt-1 text-xs text-muted">Qualifications after your name. Leave blank if not applicable.</p>
            <x-input-error :messages="$errors->get('professional_credentials')" class="mt-2" />
        </div>
        <p class="text-sm text-muted">Current prescription name: {{ $user->prescriptionName() }}</p>
        <x-primary-button>Save Professional Information</x-primary-button>
        @if (session('status') === 'professional-information-saved')
            <p role="status" class="text-sm text-green-700">Professional information saved. Submitted changes require Admin approval before appearing on new prescriptions.</p>
        @endif
    </form>
</section>

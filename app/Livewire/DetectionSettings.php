<?php

namespace App\Livewire;

use App\Models\SurveillanceAlert;
use App\Models\SurveillanceSetting;
use App\Models\SyndromeCategory;
use App\Services\SurveillanceAdministration;
use App\Services\SurveillanceSimulation;
use App\Services\SurveillanceSms;
use App\Services\TextBee;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
#[Title('Detection Settings')]
class DetectionSettings extends Component
{
    use WithPagination;

    public string $smsTestAlertId = '';

    public string $frequencyMinutes = '5';

    public bool $smsEnabled = false;

    public string $smsMode = 'Test';

    public string $choMobile = '';

    public string $testMobile = '';

    public bool $smsAuthorized = false;

    #[Locked]
    public ?string $smsDeviceStatus = null;

    public string $categoryId = '';

    public string $minimumCases = '';

    public bool $isActive = false;

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $simulation = null;

    public function mount(): void
    {
        Gate::authorize('surveillance-manage');
        $this->frequencyMinutes = (string) SurveillanceSetting::current()['frequency_minutes'];
        $sms = app(SurveillanceSms::class)->settings();
        $this->smsEnabled = $sms['enabled'];
        $this->smsMode = $sms['mode'];
        $this->choMobile = $sms['cho'];
        $this->testMobile = $sms['test'];
        $category = SyndromeCategory::orderBy('name')->first();
        if ($category !== null) {
            $this->categoryId = (string) $category->id;
            $this->updatedCategoryId();
        }
    }

    public function updatedCategoryId(): void
    {
        Gate::authorize('surveillance-manage');
        $category = SyndromeCategory::find($this->categoryId);
        $this->minimumCases = $category ? (string) SurveillanceSetting::minimumCases($category->id, SurveillanceSetting::current()) : '';
        $this->isActive = $category?->is_active ?? false;
        $this->simulation = null;
        $this->resetValidation();
    }

    public function save(): void
    {
        app(SurveillanceAdministration::class)->saveThreshold([
            'category_id' => $this->categoryId, 'minimum_cases' => $this->minimumCases, 'is_active' => $this->isActive,
        ]);
        $this->simulation = null;
        session()->flash('surveillance-status', 'Monitoring settings saved. The next check will use this threshold; previous results are preserved.');
    }

    public function testDetection(): void
    {
        Gate::authorize('surveillance-manage');
        $this->validate(['categoryId' => ['required', 'integer', 'exists:syndrome_categories,id']]);
        $this->simulation = app(SurveillanceSimulation::class)->run((int) $this->categoryId);
    }

    public function saveFrequency(): void
    {
        Gate::authorize('surveillance-manage');
        $this->validate(['frequencyMinutes' => ['required', 'integer']]);
        app(SurveillanceAdministration::class)->saveFrequency((int) $this->frequencyMinutes);
        session()->flash('surveillance-status', 'Automatic detection interval saved.');
    }

    public function saveSms(): void
    {
        app(SurveillanceSms::class)->saveSettings([
            'enabled' => $this->smsEnabled, 'mode' => $this->smsMode,
            'cho' => trim($this->choMobile), 'test' => trim($this->testMobile), 'authorized' => $this->smsAuthorized,
        ]);
        $this->smsAuthorized = false;
        session()->flash('surveillance-status', 'SMS settings saved. Changes apply to new alerts; pending messages with changed configuration require Admin review.');
    }

    public function checkSmsDevice(): void
    {
        Gate::authorize('surveillance-manage');
        $result = app(TextBee::class)->checkDevice();
        $this->smsDeviceStatus = $result['status'].': '.$result['outcome'];
    }

    public function queueSmsTest(): void
    {
        Gate::authorize('surveillance-manage');
        $this->validate(['smsTestAlertId' => ['required', 'integer', 'exists:surveillance_alerts,id']]);
        app(SurveillanceSms::class)->test((int) $this->smsTestAlertId);
        session()->flash('surveillance-status', 'Controlled test queued to the designated test recipient. Check notification history after the worker runs.');
    }

    public function retrySms(int $alertId): void
    {
        app(SurveillanceSms::class)->retry($alertId);
        session()->flash('surveillance-status', 'Failed SMS queued for controlled retry.');
    }

    public function render(): View
    {
        Gate::authorize('surveillance-manage');

        return view('livewire.detection-settings', [
            'settings' => SurveillanceSetting::current(),
            'smsTestAlerts' => SurveillanceAlert::with('result.run')
                ->where(fn ($query) => $query->whereNull('sms_status')->orWhere('sms_status', 'Failed'))
                ->whereHas('result', fn ($query) => $query->whereIn('outcome', ['Alert', 'Signal']))
                ->latest('id')->limit(50)->get()
                ->filter(fn (SurveillanceAlert $alert): bool => app(SurveillanceSms::class)->canTest($alert)),
            'smsHistory' => SurveillanceAlert::whereNotNull('sms_status')->latest('id')->paginate(15, pageName: 'smsPage'),
            'categories' => SyndromeCategory::orderBy('name')->get(),
        ]);
    }
}

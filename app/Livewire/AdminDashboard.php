<?php

namespace App\Livewire;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Admin Dashboard')]
class AdminDashboard extends Component
{
    public function render(): View
    {
        Gate::authorize('manage-accounts');

        return view('livewire.admin-dashboard');
    }
}

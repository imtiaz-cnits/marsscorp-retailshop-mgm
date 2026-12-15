<?php

namespace App\Livewire\Retail\Finance;

use App\Livewire\Concerns\AuthorizesActions;
use App\Models\Retail\RetailOpeningBalance;
use App\Services\Shared\ActivityLogger;
use App\Support\DateFilter;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

#[Title('Retail Opening Balance')]
class RetailOpeningBalanceList extends Component
{
    use AuthorizesActions;
    use WithPagination;

    public bool $showModal = false;

    public bool $showDeleteModal = false;

    #[Locked]
    public ?int $deletingId = null;

    public string $deletingLabel = '';

    #[Locked]
    public ?int $editingId = null;

    public string $date = '';

    public string $amount = '0';

    public string $note = '';

    public function openCreate(): void
    {
        $this->authorizePermission('expense');
        $this->reset(['editingId', 'note']);
        $this->date = Carbon::today()->toDateString();
        $this->amount = '0';
        $this->showModal = true;
    }

    public function openEdit(int $id): void
    {
        $this->authorizePermission('expense');
        $ob = RetailOpeningBalance::findOrFail($id);
        $this->editingId = $ob->id;
        $this->date = Carbon::parse($ob->date)->toDateString();
        $this->amount = Money::round($ob->amount);
        $this->note = (string) ($ob->note ?? '');
        $this->showModal = true;
    }

    public function save(): void
    {
        $this->authorizePermission('expense');
        $this->validate([
            'date' => ['required', 'date'],
            'amount' => ['required', 'numeric'],
        ]);

        $normalizedDate = DateFilter::parseDateString($this->date);
        if ($normalizedDate === null) {
            $this->addError('date', 'Please provide a valid date.');

            return;
        }

        $userId = (int) Auth::id();
        $payload = [
            'date' => $normalizedDate,
            'amount' => Money::round($this->amount),
            'note' => trim($this->note),
            'user_id' => $userId,
        ];

        $updatedExistingSameDate = false;
        if ($this->editingId) {
            $duplicate = RetailOpeningBalance::where('date', $normalizedDate)
                ->where('user_id', $userId)
                ->where('id', '!=', $this->editingId)
                ->exists();
            if ($duplicate) {
                $this->addError('date', 'An opening balance anchor already exists for this date.');

                return;
            }
            $ob = RetailOpeningBalance::findOrFail($this->editingId);
            $ob->update($payload);
        } else {
            $existing = RetailOpeningBalance::where('date', $normalizedDate)
                ->where('user_id', $userId)
                ->first();
            if ($existing) {
                $existing->update($payload);
                $ob = $existing;
                $updatedExistingSameDate = true;
            } else {
                $ob = RetailOpeningBalance::create($payload);
            }
        }

        ActivityLogger::log(
            ($this->editingId || $updatedExistingSameDate) ? 'Update' : 'Create',
            'Retail / Opening Balance',
            "Set Retail opening balance for {$ob->date}: ৳{$ob->amount}.",
        );
        $this->showModal = false;
        $this->dispatch(
            'toast',
            type: 'success',
            message: $updatedExistingSameDate
                ? "Updated existing opening balance for {$normalizedDate}!"
                : 'Opening balance saved!',
        );
    }

    public function confirmDelete(int $id): void
    {
        $this->authorizePermission('expense');
        $ob = RetailOpeningBalance::findOrFail($id);
        $this->deletingId = $ob->id;
        $this->deletingLabel = "opening balance for " . Carbon::parse($ob->date)->format('d-m-Y') . " (৳" . Money::round($ob->amount) . ")";
        $this->showDeleteModal = true;
    }

    public function executeDelete(): void
    {
        $this->authorizePermission('expense');
        if ($this->deletingId) {
            $this->delete($this->deletingId);
            $this->showDeleteModal = false;
            $this->deletingId = null;
            $this->deletingLabel = '';
        }
    }

    public function delete(int $id): void
    {
        $this->authorizePermission('expense');
        RetailOpeningBalance::findOrFail($id)->delete();
        $this->dispatch('toast', type: 'success', message: 'Opening balance deleted.');
    }

    public function closeModal(): void
    {
        $this->showModal = false;
    }

    public function render()
    {
        return view('livewire.retail.finance.retail-opening-balance-list', [
            'rows' => RetailOpeningBalance::orderByDesc('date')->orderByDesc('id')->paginate(20),
        ]);
    }
}

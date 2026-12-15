<?php

namespace App\Livewire\Battery\Catalog;

use App\Livewire\Concerns\AuthorizesActions;
use App\Models\Battery\BatteryBrand;
use App\Services\Shared\SafeImageUploadService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

#[Title('Battery Brand List')]
class BatteryBrandList extends Component
{
    use AuthorizesActions, WithFileUploads, WithPagination;

    public string $search = '';

    public string $statusFilter = '';

    public int $perPage = 15;

    public bool $showModal = false;

    public bool $showImageModal = false;

    public ?string $viewingImageUrl = null;

    public ?string $viewingImageTitle = null;

    #[Locked]
    public ?int $editingId = null;

    public string $name = '';

    public $image;

    #[Locked]
    public ?string $existingImage = null;

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingPerPage(): void
    {
        $this->resetPage();
    }

    public function setStatusFilter(string $status): void
    {
        $this->statusFilter = in_array($status, ['', 'active', 'inactive'], true) ? $status : '';
        $this->resetPage();
    }

    public function openCreate(): void
    {
        $this->reset(['editingId', 'name', 'image', 'existingImage']);
        $this->resetValidation();
        $this->showModal = true;
    }

    public function openEdit(int $id): void
    {
        $b = BatteryBrand::findOrFail($id);
        $this->editingId = $b->id;
        $this->name = (string) $b->name;
        $this->existingImage = $b->img_url;
        $this->image = null;
        $this->resetValidation();
        $this->showModal = true;
    }

    public function openImageModal(string $url, string $title = 'Brand Logo'): void
    {
        $this->viewingImageUrl = $url;
        $this->viewingImageTitle = $title;
        $this->showImageModal = true;
    }

    public function save(SafeImageUploadService $uploads): void
    {
        $this->authorizePermission('brand_list');

        $this->validate([
            'name' => ['required', 'string', 'max:150'],
            'image' => ['nullable', 'image', 'max:2048'],
        ]);

        $existing = $this->editingId ? BatteryBrand::findOrFail($this->editingId) : null;
        $path = $existing?->img_url;
        if ($this->image) {
            $path = $uploads->store($this->image, 'battery-brands', $path);
        }

        BatteryBrand::updateOrCreate(['id' => $this->editingId], [
            'name' => trim($this->name),
            'img_url' => $path,
            'user_id' => Auth::id(),
        ]);

        $this->showModal = false;
        $this->dispatch('toast', type: 'success', message: 'Battery brand saved!');
    }

    public bool $showDeleteModal = false;

    #[Locked]
    public ?int $deletingId = null;

    public string $deletingName = '';

    public function confirmDelete(int $id): void
    {
        $b = BatteryBrand::findOrFail($id);
        $this->deletingId = $b->id;
        $this->deletingName = (string) $b->name;
        $this->showDeleteModal = true;
    }

    public function confirmDeleteAction(SafeImageUploadService $uploads): void
    {
        $this->authorizePermission('brand_list');

        if ($this->deletingId) {
            $this->delete($this->deletingId, $uploads);
        }
        $this->showDeleteModal = false;
        $this->deletingId = null;
        $this->deletingName = '';
    }

    public function delete(int $id, SafeImageUploadService $uploads): void
    {
        $this->authorizePermission('brand_list');

        $b = BatteryBrand::findOrFail($id);
        $uploads->delete($b->img_url);
        $b->delete();
        $this->dispatch('toast', type: 'success', message: 'Battery brand deleted.');
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->showImageModal = false;
        $this->showDeleteModal = false;
        $this->viewingImageUrl = null;
        $this->deletingId = null;
    }

    public function render()
    {
        $query = BatteryBrand::query()
            ->when(trim($this->search) !== '', fn ($q) => $q->where('name', 'like', '%'.trim($this->search).'%'))
            ->when($this->statusFilter === 'inactive', fn ($q) => $q->whereRaw('1 = 0'))
            ->orderByDesc('id');

        return view('livewire.battery.catalog.battery-brand-list', [
            'brands' => $query->paginate($this->perPage),
        ]);
    }
}

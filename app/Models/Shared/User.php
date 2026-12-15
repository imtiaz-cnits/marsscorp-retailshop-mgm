<?php

namespace App\Models\Shared;

use App\Support\PermissionRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    public const DEVELOPER_EMAIL = 'dev@marsscorp.com';

    protected $table = 'users';

    protected static function booted(): void
    {
        static::deleting(function (User $user): void {
            if ($user->isDeveloper()) {
                throw new \RuntimeException('Protected developer account cannot be deleted.');
            }
        });

        static::updating(function (User $user): void {
            $wasDeveloper = strtolower(trim((string) $user->getOriginal('email'))) === self::DEVELOPER_EMAIL;
            if (! $wasDeveloper) {
                return;
            }

            if ($user->isDirty(['email', 'role', 'status', 'password'])) {
                $actor = auth()->user();
                $isAuthorizedDeveloper = $actor instanceof self && $actor->isDeveloper();
                $isNonTestConsole = ! auth()->check() && app()->runningInConsole() && ! app()->runningUnitTests();

                if (! $isAuthorizedDeveloper && ! $isNonTestConsole) {
                    throw new \RuntimeException('Protected developer account credentials and role cannot be modified by unauthorized actors.');
                }

                if (strtolower(trim((string) $user->email)) !== self::DEVELOPER_EMAIL) {
                    throw new \RuntimeException('Protected developer account email cannot be changed.');
                }
            }
        });
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $q->whereNull('email')
                ->orWhereRaw('LOWER(email) != ?', [self::DEVELOPER_EMAIL]);
        });
    }

    public function isDeveloper(): bool
    {
        return strtolower(trim((string) $this->email)) === self::DEVELOPER_EMAIL;
    }

    protected $attributes = [
        'mobile' => '',
        'otp' => '0',
    ];

    protected $fillable = [
        'img_url',
        'name',
        'email',
        'mobile',
        'password',
        'otp',
        'otp_expires_at',
        'status',
        'role',
        'permissions',
    ];

    protected $hidden = [
        'password',
        'otp',
    ];

    protected function casts(): array
    {
        return [
            'otp_expires_at' => 'datetime',
            'permissions' => 'array',
        ];
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(UserActivityLog::class, 'user_id');
    }

    public function isAdmin(): bool
    {
        return PermissionRegistry::isAdmin($this);
    }

    public function isSuperAdmin(): bool
    {
        return PermissionRegistry::isSuperAdmin($this);
    }

    public function canAccess(string $permission): bool
    {
        return PermissionRegistry::allows($this, $permission);
    }

    public function canViewProfit(): bool
    {
        return PermissionRegistry::canViewProfit($this);
    }

    public function avatarUrl(): string
    {
        if ($this->img_url && file_exists(public_path($this->img_url))) {
            $ver = $this->updated_at?->timestamp ?? filemtime(public_path($this->img_url));

            return asset($this->img_url).($ver ? '?v='.$ver : '');
        }

        return asset('backend/assets/img/profile-img.png');
    }

    public function isApproved(): bool
    {
        return strtolower(trim((string) $this->status)) === 'approved';
    }
}

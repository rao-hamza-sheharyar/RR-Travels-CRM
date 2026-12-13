<?php

namespace App\Models;

use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements PasskeyUser
{
    use PasskeyAuthenticatable;

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'role',
        'inquiry_role',
        'subscription',
        'status',
        'must_change_password',
        'password_changed_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'password_changed_at' => 'datetime',
        ];
    }

    public function isAdmin(): bool
    {
        return in_array($this->role, ['Super Admin', 'Admin'], true);
    }

    public function isManager(): bool
    {
        return in_array($this->role, ['Super Admin', 'Admin', 'Manager'], true);
    }

    public function isAgent(): bool
    {
        return $this->role === 'Agent';
    }

    public function isInquiryManager(): bool
    {
        return strtolower(trim((string) $this->inquiry_role)) === 'inquiry_manager';
    }

    public function canViewAllInquiries(): bool
    {
        // FINANCE_INQUIRY_ACCESS_V1
        return in_array($this->role, ['Super Admin', 'super_admin', 'Admin', 'Manager', 'Finance', 'Finance Team'], true)
            || $this->isInquiryManager();
    }

    public function canAssignInquiries(): bool
    {
        return $this->canViewAllInquiries();
    }

    public function isFinance(): bool
    {
        return in_array($this->role, ['Finance', 'Finance Team'], true);
    }

    public function isVisaOfficer(): bool
    {
        return $this->role === 'Visa Officer';
    }
}

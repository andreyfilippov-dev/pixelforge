<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\OrderStatus;
use App\Support\Money;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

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
        ];
    }

    public function imageGenerations(): HasMany
    {
        return $this->hasMany(ImageGeneration::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * The money the client has, in micro-units (× 1,000,000): top-ups (transactions) minus what they were charged
     * for their generations (orders.user_price = real price + markup). Read-only.
     */
    protected function balance(): Attribute
    {
        return Attribute::get(fn (): int => (int) $this->transactions()->sum('amount') - (int) $this->orders()->sum('user_price'))->shouldCache();
    }

    /**
     * Money the user can spend on a new generation, in micro-units: the balance minus what's reserved for
     * generations that haven't finished yet (their maximum price incl. markup). Computed fresh (not cached).
     */
    public function availableBalance(): int
    {
        $balance = (int) $this->transactions()->sum('amount') - (int) $this->orders()->sum('user_price');

        $reserved = $this->orders()
            ->whereIn('status', [OrderStatus::Pending, OrderStatus::Submitted])
            ->whereNull('user_price')
            ->whereNotNull('estimated_price')
            ->pluck('estimated_price')
            ->sum(fn (int $estimate) => Money::withMarkup($estimate));

        return $balance - $reserved;
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }
}

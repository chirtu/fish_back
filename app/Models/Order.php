<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** @mixin \Eloquent */
class Order extends Model
{
    protected $fillable = ['status', 'customer_id', 'shipping_id', 'confirmed_at', 'delivered_at', 'description'];

    protected $casts = [
        'id' => 'integer',
        'customer_id' => 'integer',
        'shipping_id' => 'integer',
        'confirmed_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];

    public static function referenceFor(int $id): string
    {
        return 'FH-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    public function reference(): string
    {
        return self::referenceFor($this->id);
    }

    public function products()
    {
        return $this->belongsToMany(Product::class, 'order_items')->withPivot('quantity');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function completedPayments(): HasMany
    {
        return $this->payments()->where('status', 'COMPLETED');
    }

    public function shippingAddress(): BelongsTo
    {
        return $this->belongsTo(Address::class, 'shipping_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}

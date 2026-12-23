<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    protected $fillable = ['name', 'phone', 'phone_normalized', 'email', 'whatsapp', 'credit_limit'];

    public function sales()
    {
        return $this->hasMany(Sale::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    /** All payments received from this customer across their invoices. */
    public function payments()
    {
        return $this->hasMany(InvoicePayment::class, 'customer_id');
    }

    public static function findOrCreateFromData(array $data): self
    {
        $phone = $data['phone'] ?? null;
        if ($phone) {
            return static::firstOrCreate(['phone' => $phone], $data);
        }
        return static::create($data);
    }
}

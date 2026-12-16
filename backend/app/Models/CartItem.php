<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Một dòng trong giỏ dịch vụ của khách (bảng cart_items).
 */
class CartItem extends Model
{
    protected $table = 'cart_items';

    protected $fillable = [
        'user_id',
        'salon_id',
        'service_id',
        'stylist_id',
        'booking_date',
        'start_time',
    ];

    protected function casts(): array
    {
        return [
            'booking_date' => 'date:Y-m-d',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function salon(): BelongsTo
    {
        return $this->belongsTo(Salon::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function stylist(): BelongsTo
    {
        return $this->belongsTo(Stylist::class);
    }

    /** Định dạng trả về cho js/cart.js */
    public function toCartArray(): array
    {
        $item = [
            'salonId' => (int) $this->salon_id,
            'serviceId' => (string) $this->service_id,
        ];

        if ($this->stylist_id && $this->booking_date && $this->start_time) {
            $item['stylistId'] = (string) $this->stylist_id;
            $item['date'] = $this->booking_date->format('Y-m-d');
            $item['time'] = $this->start_time;
        }

        return $item;
    }
}

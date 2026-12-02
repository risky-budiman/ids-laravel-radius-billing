<?php

namespace App\Models;

use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;

use Laravel\Sanctum\HasApiTokens;

class Customer extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, LogsActivity;

    const STATUS_NEW = 'new';
    const STATUS_WAITING_ACTIVATION = 'waiting_activation';
    const STATUS_ACTIVE = 'active';
    const STATUS_SUSPENDED = 'suspended';
    const STATUS_WAITING_DISMANTLE = 'waiting_dismantle';
    const STATUS_DISMANTLED = 'dismantled';
    const STATUS_CANCELED = 'canceled';

    /** Layanan sudah/akan dicabut: pembayaran tidak boleh mengaktifkan kembali. */
    const TERMINATED_STATUSES = [self::STATUS_WAITING_DISMANTLE, self::STATUS_DISMANTLED, self::STATUS_CANCELED];

    /**
     * Status yang tetap dibuatkan invoice langganan otomatis. Pelanggan terisolir TETAP ditagih;
     * batal (terminate), menunggu dismantle & dicabut TIDAK ditagih (keputusan bisnis).
     */
    const BILLABLE_STATUSES = [self::STATUS_ACTIVE, self::STATUS_SUSPENDED];

    const TYPE_PERSONAL = 'personal';
    const TYPE_CORPORATE = 'corporate';
    const TYPE_VIP = 'vip';

    protected static function boot()
    {
        parent::boot();

        static::addGlobalScope(new Scopes\SalesCustomerScope());

        static::deleting(function ($customer) {
            foreach(['identity_photo', 'house_photo', 'cpe_photo'] as $field) {
                if ($customer->$field) {
                    Storage::disk('public')->delete($customer->$field);
                }
            }
        });
    }

    protected $fillable = [
        'customer_code',
        'region_code',
        'sto_code',
        'stb_code',
        'partner_id',
        'commission_rate',
        'commission_type',
        'username',
        'ktp',
        'name',
        'email',
        'phone',
        'expo_push_token',
        'address',
        'latitude',
        'longitude',
        'package_id',
        'discount_type',
        'discount_value',
        'is_active',
        'status',
        'billing_type',
        'billing_method',
        'billing_day',
        'billing_due_day',
        'billing_next_date',
        'billing_due_date',
        'expired_at',
        'activated_at',
        'terminated_at',
        'suspended_at',
        'scheduled_activation_at',
        'installation_fee',
        'installation_paid_at',
        'installation_bank_account_id',
        'activation_grace_expires_at',
        'installation_reminder_sent_at',
        'use_tax',
        'odc_id',
        'odp_id',
        'odp_port',
        'cable_length',
        'vlan_id',
        'static_ip',
        'customer_type',
        'identity_photo',
        'house_photo',
        'cpe_photo',
        'cpe_brand',
        'cpe_model',
        'cpe_mac',
        'description',
        'olt_id',
        'onu_sn',
        'onu_index',
        'onu_type',
        'password',
        'current_month_usage_gb',
        'last_usage_sync',
        'sales_id',
        'sales_commission_rate',
        'sales_commission_type',
    ];

    protected $hidden = [
        'remember_token',
    ];

    protected $casts = [
        'billing_next_date' => 'date',
        'billing_due_date' => 'date',
        'expired_at' => 'date',
        'activated_at' => 'datetime',
        'terminated_at' => 'datetime',
        'suspended_at' => 'datetime',
        'scheduled_activation_at' => 'date',
        'installation_paid_at' => 'datetime',
        'activation_grace_expires_at' => 'datetime',
        'installation_reminder_sent_at' => 'datetime',
        'installation_fee' => 'decimal:2',
        'is_active' => 'boolean',
        'use_tax' => 'boolean',
        // 'password' => 'hashed',
        'commission_rate' => 'decimal:2',
        'current_month_usage_gb' => 'decimal:2',
        'last_usage_sync' => 'datetime',
    ];

    /**
     * Calculate prorata amount for the first month (Postpaid Cycle)
     */
    public function calculateProrata($price)
    {
        $now = now();
        $daysInMonth = $now->daysInMonth;
        $remainingDays = $daysInMonth - $now->day + 1; // Including today
        
        if ($remainingDays <= 0) return 0;
        
        return ($remainingDays / $daysInMonth) * $price;
    }

    /**
     * Aturan validasi "pelanggan ada & terlihat oleh pengguna ini". `exists:customers,id` membaca tabel langsung
     * (tanpa global scope), sehingga Sales bisa menautkan tiket ke pelanggan yang bukan referalnya.
     */
    public static function visibleIdRule(): \Illuminate\Validation\Rules\Exists
    {
        $sales = Scopes\SalesCustomerScope::salesUser();

        return \Illuminate\Validation\Rule::exists('customers', 'id')
            ->when($sales, fn ($rule) => $rule->where('sales_id', $sales->id));
    }

    /**
     * ID pelanggan 12 digit (wilayah 3 + STO 3 + STB 3 + nomor 3) yang belum dipakai.
     * Dulu impor mengambil 3 digit acak tanpa cek, sehingga bisa bentrok dengan pelanggan lain.
     * Mengembalikan null bila 900 nomor (100–999) untuk prefix itu sudah habis.
     *
     * @param  list<string>  $reserved  kode yang sudah dipakai dalam proses yang sama (mis. pratinjau impor)
     */
    public static function nextFreeCode(string $prefix9, array $reserved = []): ?string
    {
        $used = static::withoutGlobalScope(Scopes\SalesCustomerScope::class)
            ->where('customer_code', 'like', $prefix9 . '%')->pluck('customer_code')
            ->merge($reserved)->flip();
        $free = array_values(array_filter(range(100, 999), fn ($n) => ! isset($used[$prefix9 . $n])));

        return $free ? $prefix9 . $free[random_int(0, count($free) - 1)] : null;
    }

    /**
     * Sync and update the next billing dates based on type and method
     */
    public function syncBillingDates()
    {
        $now = now();
        
        if ($this->billing_type === 'postpaid') {
            if ($this->billing_method === 'cycle') {
                // Next invoice is 1st of next month, due 20th
                $base = $this->billing_next_date ?? $now;
                $this->billing_next_date = $base->copy()->startOfMonth()->addMonth();
                $this->billing_due_date = $this->billing_next_date->copy()->day($this->billing_due_day ?? 20);
            } elseif ($this->billing_method === 'fixed') {
                // Anniversary logic
                $anniversary = $this->activated_at ? $this->activated_at->day : $now->day;
                
                // If we don't have a due date yet, set it to next month anniversary
                if (!$this->billing_due_date) {
                    $nextMonth = $now->copy()->startOfMonth()->addMonth();
                    $this->billing_due_date = $nextMonth->day(min($anniversary, $nextMonth->daysInMonth));
                } else {
                    // Advance to next month
                    $nextMonth = $this->billing_due_date->copy()->startOfMonth()->addMonth();
                    $this->billing_due_date = $nextMonth->day(min($anniversary, $nextMonth->daysInMonth));
                }
                
                // Invoice generated -7 days before due date
                $this->billing_next_date = $this->billing_due_date->copy()->subDays(7);
            }
        } elseif ($this->billing_type === 'prepaid') {
            if ($this->billing_method === 'fixed') {
                $anniversary = $this->activated_at ? $this->activated_at->day : $now->day;
                
                if (!$this->billing_due_date) {
                    $nextMonth = $now->copy()->startOfMonth()->addMonth();
                    $this->billing_due_date = $nextMonth->day(min($anniversary, $nextMonth->daysInMonth));
                } else {
                    $nextMonth = $this->billing_due_date->copy()->startOfMonth()->addMonth();
                    $this->billing_due_date = $nextMonth->day(min($anniversary, $nextMonth->daysInMonth));
                }
                
                $this->billing_next_date = $this->billing_due_date->copy()->subDays(7);
                // Also update expired_at to match the end of the paid period
                $this->expired_at = $this->billing_due_date->copy();
            } elseif ($this->billing_method === 'renewal') {
                // Extend by 30 days
                $baseDate = ($this->expired_at && $this->expired_at->isFuture()) ? $this->expired_at : $now;
                $this->expired_at = $baseDate->copy()->addDays(30);
                
                // For renewal, next_date is maybe when we should remind them (e.g. 3 days before)
                $this->billing_next_date = $this->expired_at->copy()->subDays(3);
            }
        }
        
        $this->save();
    }

    /**
     * Helper to check if user is a customer (for shared layouts)
     */
    public function isCustomer()
    {
        return true;
    }

    /**
     * Role Check Compatibility for Middleware
     */
    public function hasRole($role)
    {
        if (is_array($role)) {
            return in_array('customer', $role);
        }
        return $role === 'customer';
    }

    public function package()
    {
        return $this->belongsTo(Package::class);
    }

    public function odc()
    {
        return $this->belongsTo(Odc::class);
    }

    public function odp()
    {
        return $this->belongsTo(Odp::class);
    }

    public function tickets()
    {
        return $this->hasMany(Ticket::class);
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class);
    }

    public function olt()
    {
        return $this->belongsTo(Olt::class);
    }

    public function signalCache()
    {
        return $this->hasOne(CustomerSignalCache::class);
    }

    public function partner()
    {
        return $this->belongsTo(User::class, 'partner_id');
    }

    public function sales()
    {
        return $this->belongsTo(User::class, 'sales_id');
    }

    public function salesCommissions()
    {
        return $this->hasMany(SalesCommission::class);
    }
}

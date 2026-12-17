<?php

namespace Kesify\MicroserviceSkeleton\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;
use Kesify\MicroserviceSkeleton\Traits\UUID;
use Laravel\Passport\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Model
{
    use HasApiTokens,HasRoles, HasFactory, Notifiable, UUID, Authenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'email',
        'password',
        'title',
        'first_name',
        'last_name',
        'dob',
        'gender',
        'status',
        'active',
        'avatar_id',
        'email_verified_at',
        'deleted',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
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
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'active' => 'boolean',
        'deleted' => 'boolean',
    ];

    protected $appends = ['avatar'];

    public function avatarFile(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(FileStorage::class, 'avatar_id', 'id')->where('active', true);
    }

    public function getAvatarAttribute()
    {
        return $this->avatarFile?->url;
    }
}

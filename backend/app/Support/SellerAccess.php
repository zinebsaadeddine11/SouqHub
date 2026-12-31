<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class SellerAccess
{
    public static function shopOwnerId(User $user): ?int
    {
        if ($user->role === 'seller') {
            return (int) $user->id;
        }

        if ($user->role === 'collaborator') {
            $sellerId = DB::table('shop_collaborators')
                ->join('users', 'shop_collaborators.seller_id', '=', 'users.id')
                ->where('shop_collaborators.user_id', $user->id)
                ->where('users.role', 'seller')
                ->value('shop_collaborators.seller_id');

            return $sellerId ? (int) $sellerId : null;
        }

        return null;
    }

    public static function permission(User $user): ?string
    {
        if ($user->role === 'seller') {
            return 'owner';
        }

        if ($user->role === 'collaborator') {
            $permission = DB::table('shop_collaborators')
                ->join('users', 'shop_collaborators.seller_id', '=', 'users.id')
                ->where('shop_collaborators.user_id', $user->id)
                ->where('users.role', 'seller')
                ->value('shop_collaborators.permission');

            return in_array($permission, ['catalog', 'orders'], true) ? $permission : null;
        }

        return null;
    }

    public static function canManageShop(User $user): bool
    {
        return self::shopOwnerId($user) !== null;
    }

    public static function canManageCatalog(User $user): bool
    {
        return in_array(self::permission($user), ['owner', 'catalog'], true);
    }

    public static function canManageOrders(User $user): bool
    {
        return in_array(self::permission($user), ['owner', 'orders'], true);
    }

    public static function canManageTeam(User $user): bool
    {
        return $user->role === 'seller';
    }
}

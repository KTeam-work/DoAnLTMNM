<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantDashboardController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        abort_unless($user && $user->role === 'tenant', 403);

        // Phòng đang trống và có bài đăng được duyệt, còn hạn.
        $roomsQuery = DB::table('rooms')
            ->leftJoin(
                'properties',
                'properties.id',
                '=',
                'rooms.property_id'
            )
            ->select(
                'rooms.*',
                'properties.address as property_address'
            )
            ->selectSub(function ($query) {
                $query->from('rental_posts as rp')
                    ->join('rental_post_images as rpi', 'rpi.rental_post_id', '=', 'rp.id')
                    ->whereColumn('rp.room_id', 'rooms.id')->where('rp.status', 'published')
                    ->where(fn ($q) => $q->whereNull('rp.published_at')->orWhere('rp.published_at', '<=', now()))
                    ->where(fn ($q) => $q->whereNull('rp.expired_at')->orWhere('rp.expired_at', '>', now()))
                    ->orderByDesc('rp.published_at')->orderByDesc('rp.id')
                    ->orderByDesc('rpi.is_thumbnail')->orderBy('rpi.sort_order')->select('rpi.image_path')->limit(1);
            }, 'post_image')
            ->where('rooms.status', 'available')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('contracts')
                    ->whereColumn('contracts.room_id', 'rooms.id')
                    ->where('contracts.status', 'active');
            })
            ->where('properties.status', 'active')
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('rental_posts')
                    ->whereColumn('rental_posts.room_id', 'rooms.id')
                    ->where('rental_posts.status', 'published')
                    ->where(function ($q) {
                        $q->whereNull('rental_posts.published_at')
                            ->orWhere(
                                'rental_posts.published_at',
                                '<=',
                                now()
                            );
                    })
                    ->where(function ($q) {
                        $q->whereNull('rental_posts.expired_at')
                            ->orWhere(
                                'rental_posts.expired_at',
                                '>',
                                now()
                            );
                    });
            });

        // Lọc theo khu vực, tên phòng hoặc mã phòng.
        if ($request->filled('location')) {
            $keyword = trim($request->input('location'));

            $roomsQuery->where(function ($query) use ($keyword) {
                $query->where('rooms.name', 'like', "%{$keyword}%")
                    ->orWhere(
                        'rooms.room_code',
                        'like',
                        "%{$keyword}%"
                    )
                    ->orWhere(
                        'properties.address',
                        'like',
                        "%{$keyword}%"
                    );
            });
        }

        // Giá thuê tối đa.
        if ($request->filled('max_price')) {
            $maxPrice = str_replace('.', '', (string) $request->input('max_price'));

            if (is_numeric($maxPrice) && $maxPrice >= 0) {
                $roomsQuery->where('rooms.price', '<=', $maxPrice);
            }
        }

        // Diện tích tối thiểu.
        if ($request->filled('min_area')) {
            $minArea = $request->input('min_area');

            if (is_numeric($minArea) && $minArea >= 0) {
                $roomsQuery->where('rooms.area', '>=', $minArea);
            }
        }

        $rooms = $roomsQuery
            ->orderByDesc('rooms.created_at')
            ->limit(6)
            ->get();

        // Danh sách phòng đã yêu thích của người đang đăng nhập.
        $favoritesByRoom = DB::table('favorites')
            ->where('user_id', $user->id)
            ->get(['id', 'room_id'])
            ->mapWithKeys(fn ($favorite) => [
                (int) $favorite->room_id => (int) $favorite->id,
            ])
            ->all();

        // Lịch xem phòng của chính người thuê hiện tại.
        $appointments = DB::table('viewing_appointments')
            ->join(
                'rooms',
                'rooms.id',
                '=',
                'viewing_appointments.room_id'
            )
            ->leftJoin(
                'properties',
                'properties.id',
                '=',
                'rooms.property_id'
            )
            ->where('viewing_appointments.tenant_id', $user->id)
            ->select(
                'viewing_appointments.*',
                'rooms.name as room_name',
                'rooms.room_code',
                'properties.address as property_address'
            )
            ->orderByDesc('viewing_appointments.appointment_date')
            ->orderByDesc('viewing_appointments.appointment_time')
            ->limit(5)
            ->get();

       return view('tenant.dashboard', [
        'user' => $user,
        'lastName' => $user->last_name ?? $user->name,
        'rooms' => $rooms,
        'favoriteIdsByRoom' => $favoritesByRoom,
        'appointments' => $appointments,
    ]);
    }
}

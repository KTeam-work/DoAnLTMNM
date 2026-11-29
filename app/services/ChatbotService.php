<?php

namespace App\Services;

use App\Models\User;
use App\Models\Room;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\Property;
use App\Models\ViewingAppointment;
use App\Models\MaintenanceRequest;
use App\Models\RentalPost;
use App\Models\PostReport;
use App\Models\Review;
use App\Models\Favorite;
use App\Models\Payment;
use App\Models\Notification;
use Carbon\Carbon;

class ChatbotService
{
    protected $gemini;

    public function __construct(GeminiService $gemini)
    {
        $this->gemini = $gemini;
    }

    
    private function buildContext(?User $user = null): array
    {
        $role = $user?->role ?? 'tenant';
        $context = [
            'vai_tro' => $role,
            'ten_nguoi_dung' => $user?->name ?? 'Khách',
        ];

        // NGƯỜI THUÊ (TENANT) HOẶC KHÁCH CHƯA ĐĂNG NHẬP
        if ($role === 'tenant' || !$user) {
         
            $rooms = Room::with(['property.owner', 'amenities'])
                ->where('status', 'available')
                ->whereHas('property', fn ($query) => $query->where('status', 'active'))
                ->whereHas('rentalPosts', function ($query) {
                    $query->where('status', 'published')
                        ->where(fn ($query) => $query->whereNull('published_at')->orWhere('published_at', '<=', now()))
                        ->where(fn ($query) => $query->whereNull('expired_at')->orWhere('expired_at', '>', now()));
                })
                ->orderByDesc('created_at')
                ->limit(35)
                ->get();

            $context['danh_sach_phong'] = $this->formatRooms($rooms);

            // Dữ liệu cá nhân của người thuê (chỉ lấy nếu đã đăng nhập)
            if ($user) {
                // Hợp đồng thuê của người dùng
                $myContracts = Contract::with(['room.property', 'owner'])
                    ->where('tenant_id', $user->id)
                    ->get();

                $context['hop_dong_cua_toi'] = $myContracts->map(function ($c) {
                    return [
                        'ma_hop_dong' => $c->contract_code ?? ('HD-' . $c->id),
                        'phong' => $c->room?->name ?? 'Chưa rõ',
                        'khu_tro' => $c->room?->property?->name ?? 'Chưa rõ',
                        'chu_tro' => $c->owner?->name ?? 'Chủ trọ',
                        'sdt_chu_tro' => $c->owner?->phone ?? '',
                        'gia_thue' => number_format((float) $c->rent, 0, ',', '.') . ' VNĐ/tháng',
                        'tien_coc' => number_format((float) $c->deposit, 0, ',', '.') . ' VNĐ',
                        'ngay_bat_dau' => $c->start_date ? $c->start_date->format('d/m/Y') : 'Chưa rõ',
                        'ngay_ket_thuc' => $c->end_date ? $c->end_date->format('d/m/Y') : 'Không thời hạn',
                        'trang_thai' => match($c->status) {
                            'active' => 'Đang hiệu lực',
                            'draft' => 'Bản nháp',
                            'expired' => 'Đã hết hạn',
                            'terminated' => 'Đã thanh lý',
                            default => $c->status
                        },
                    ];
                })->toArray();

                // Hóa đơn của người thuê
                $contractIds = $myContracts->pluck('id');
                $myInvoices = Invoice::with('contract.room')
                    ->whereIn('contract_id', $contractIds)
                    ->orderBy('created_at', 'desc')
                    ->limit(10)
                    ->get();

                $context['hoa_don_cua_toi'] = $myInvoices->map(function ($inv) {
                    return [
                        'ma_hoa_don' => $inv->invoice_code ?? ('HDN-' . $inv->id),
                        'phong' => $inv->contract?->room?->name ?? 'Phòng',
                        'thang_tinh_tien' => $inv->billing_month ? Carbon::parse($inv->billing_month)->format('m/Y') : '',
                        'tong_tien' => number_format((float) $inv->total, 0, ',', '.') . ' VNĐ',
                        'han_thanh_toan' => $inv->due_date ? Carbon::parse($inv->due_date)->format('d/m/Y') : '',
                        'trang_thai' => match($inv->status) {
                            'paid' => 'Đã thanh toán',
                            'unpaid' => 'Chưa thanh toán',
                            'pending' => 'Chờ xác nhận',
                            'overdue' => 'Quá hạn',
                            'cancelled' => 'Đã hủy',
                            default => $inv->status
                        },
                    ];
                })->toArray();

                // Lịch hẹn xem phòng của người thuê
                $context['lich_hen_xem_phong_cua_toi'] = ViewingAppointment::with('room.property')
                    ->where('tenant_id', $user->id)
                    ->latest()
                    ->limit(5)
                    ->get()
                    ->map(fn($a) => [
                        'phong' => $a->room?->name ?? 'Phòng',
                        'khu_tro' => $a->room?->property?->name ?? '',
                        'ngay_hen' => $a->appointment_date ? $a->appointment_date->format('d/m/Y') : '',
                        'gio_hen' => $a->appointment_time ?? '',
                        'trang_thai' => match($a->status) {
                            'pending' => 'Chờ chủ trọ duyệt',
                            'confirmed', 'approved' => 'Đã xác nhận',
                            'completed' => 'Đã xem xong',
                            'cancelled' => 'Đã hủy',
                            'rejected' => 'Bị từ chối',
                            default => $a->status,
                        },
                        'ghi_chu_chu_tro' => $a->owner_note ?? '',
                    ])->toArray();

                // Yêu cầu sửa chữa / bảo trì của người thuê
                $context['yeu_cau_sua_chua_cua_toi'] = MaintenanceRequest::with('room')
                    ->where('tenant_id', $user->id)
                    ->latest()
                    ->limit(5)
                    ->get()
                    ->map(fn($m) => [
                        'tieu_de' => $m->title,
                        'phong' => $m->room?->name ?? 'Phòng',
                        'trang_thai' => match($m->status) {
                            'pending' => 'Chờ tiếp nhận',
                            'processing', 'in_progress' => 'Đang sửa chữa',
                            'completed', 'resolved' => 'Đã hoàn thành',
                            'rejected' => 'Đã từ chối',
                            default => $m->status,
                        },
                        'chi_phi' => $m->cost ? number_format((float) $m->cost, 0, ',', '.') . ' VNĐ' : 'Chưa phát sinh',
                    ])->toArray();

                // Phòng đã lưu yêu thích
                $context['phong_yeu_thich'] = Favorite::with('room.property')
                    ->where('user_id', $user->id)
                    ->latest()
                    ->limit(10)
                    ->get()
                    ->map(fn($f) => [
                        'phong' => $f->room?->name ?? 'Phòng',
                        'khu_tro' => $f->room?->property?->name ?? '',
                        'gia' => $f->room ? number_format((float) $f->room->price, 0, ',', '.') . ' VNĐ/tháng' : '',
                    ])->toArray();

                $context['thong_bao_chua_doc'] = Notification::where('user_id', $user->id)
                    ->whereNull('read_at')
                    ->count();
            }
        }

        // 2. CHỦ TRỌ (OWNER)
        elseif ($role === 'owner') {
            // Lấy tất cả phòng thuộc khu trọ của chủ trọ này
            $rooms = Room::with(['property', 'amenities'])
                ->whereHas('property', function ($q) use ($user) {
                    $q->where('owner_id', $user->id);
                })
                ->get();

            $totalRooms = $rooms->count();
            $rentedRooms = $rooms->where('status', 'rented')->count();
            $availableRooms = $rooms->where('status', 'available')->count();
            $maintenanceRooms = $rooms->where('status', 'maintenance')->count();
            $occupancyRate = $totalRooms > 0 ? round(($rentedRooms / $totalRooms) * 100, 1) : 0;

            // Hóa đơn thuộc các khu trọ của chủ trọ
            $ownerPropertyIds = Property::where('owner_id', $user->id)->pluck('id');
            $ownerRoomIds = Room::whereIn('property_id', $ownerPropertyIds)->pluck('id');
            $ownerContractIds = Contract::whereIn('room_id', $ownerRoomIds)->pluck('id');

            $invoices = Invoice::whereIn('contract_id', $ownerContractIds)->get();

            $unpaidInvoices = $invoices->whereIn('status', ['unpaid', 'overdue', 'pending']);
            $totalUnpaidAmount = (float) $unpaidInvoices->sum('total');

            // Doanh thu thực thu trong tháng hiện tại, đồng nhất với dashboard chủ trọ.
            $currentMonth = Carbon::now()->startOfMonth();
            $paidThisMonth = Payment::where('status', 'success')
                ->whereNotNull('paid_at')
                ->whereBetween('paid_at', [$currentMonth, $currentMonth->copy()->endOfMonth()])
                ->whereHas('invoice', fn ($query) => $query->whereIn('contract_id', $ownerContractIds))
                ->sum('amount');

            // Lịch hẹn xem phòng của chủ trọ
            $pendingAppointments = ViewingAppointment::whereIn('room_id', $ownerRoomIds)
                ->where('status', 'pending')
                ->count();
            $upcomingAppointments = ViewingAppointment::with(['room', 'tenant'])
                ->whereIn('room_id', $ownerRoomIds)
                ->whereIn('status', ['pending', 'confirmed', 'approved'])
                ->orderBy('appointment_date')
                ->limit(5)
                ->get()
                ->map(fn($a) => [
                    'khach_hang' => $a->tenant?->name ?? 'Khách',
                    'phong' => $a->room?->name ?? 'Phòng',
                    'ngay_hen' => $a->appointment_date ? $a->appointment_date->format('d/m/Y') : '',
                    'gio_hen' => $a->appointment_time ?? '',
                    'trang_thai' => $a->status === 'pending' ? 'Chờ duyệt' : 'Đã xác nhận',
                ])->toArray();

            // Yêu cầu sửa chữa / bảo trì của chủ trọ
            $openMaintenances = MaintenanceRequest::with('room')
                ->whereIn('room_id', $ownerRoomIds)
                ->whereIn('status', ['pending', 'processing'])
                ->latest()
                ->limit(5)
                ->get();
            $openMaintenanceCount = MaintenanceRequest::whereIn('room_id', $ownerRoomIds)
                ->whereIn('status', ['pending', 'processing'])
                ->count();

            // Hợp đồng đang hiệu lực & sắp hết hạn trong 30 ngày
            $activeContractsCount = Contract::whereIn('id', $ownerContractIds)->where('status', 'active')->count();
            $expiringContracts = Contract::with(['room', 'tenant'])
                ->whereIn('id', $ownerContractIds)
                ->where('status', 'active')
                ->whereNotNull('end_date')
                ->whereBetween('end_date', [now()->startOfDay(), now()->addDays(30)->endOfDay()])
                ->get()
                ->map(fn($c) => [
                    'phong' => $c->room?->name ?? 'Phòng',
                    'khach_thue' => $c->tenant?->name ?? 'Khách',
                    'ngay_het_han' => $c->end_date ? $c->end_date->format('d/m/Y') : '',
                ])->toArray();

            // Tin đăng & Đánh giá & Phí nền tảng 5%
            $ownerPosts = RentalPost::whereIn('room_id', $ownerRoomIds)->get();
            $ownerReviews = Review::whereIn('room_id', $ownerRoomIds)->where('status', 'visible');
            $ownerInvoiceIds = $invoices->pluck('id');
            $ownerPayments = Payment::whereIn('invoice_id', $ownerInvoiceIds)->where('status', 'success')->whereNotNull('platform_fee');

            $context['thong_ke_chu_tro'] = [
                'tong_so_khu_tro' => $ownerPropertyIds->count(),
                'tong_so_phong' => $totalRooms,
                'phong_dang_thue' => $rentedRooms,
                'phong_con_trong' => $availableRooms,
                'phong_bao_tri' => $maintenanceRooms,
                'ty_le_lap_day' => $occupancyRate . '%',
                'hop_dong_dang_hieu_luc' => $activeContractsCount,
                'doanh_thu_thang_nay' => number_format((float) $paidThisMonth, 0, ',', '.') . ' VNĐ',
                'so_hoa_don_chua_thu' => $unpaidInvoices->count(),
                'tong_tien_chua_thu' => number_format($totalUnpaidAmount, 0, ',', '.') . ' VNĐ',
                'phi_san_5_phan_tram_da_dong' => number_format((float) (clone $ownerPayments)->where('fee_payment_status', 'paid')->sum('platform_fee'), 0, ',', '.') . ' VNĐ',
                'phi_san_5_phan_tram_cho_dong' => number_format((float) (clone $ownerPayments)->where('fee_payment_status', 'pending')->sum('platform_fee'), 0, ',', '.') . ' VNĐ',
                'lich_hen_cho_duyet' => $pendingAppointments,
                'su_co_can_xu_ly' => $openMaintenanceCount,
                'tin_dang_dang_hien_thi' => $ownerPosts->where('status', 'published')->count(),
                'tin_dang_cho_duyet' => $ownerPosts->where('status', 'pending')->count(),
                'diem_danh_gia_trung_binh' => ($cnt = (clone $ownerReviews)->count()) > 0 ? round((clone $ownerReviews)->avg('rating'), 1) . ' / 5 (' . $cnt . ' lượt)' : 'Chưa có đánh giá',
                'thong_bao_chua_doc' => Notification::where('user_id', $user->id)->whereNull('read_at')->count(),
            ];

            $context['lich_hen_sap_toi'] = $upcomingAppointments;
            $context['su_co_can_xu_ly_chi_tiet'] = $openMaintenances->map(fn($m) => [
                'phong' => $m->room?->name ?? 'Phòng',
                'tieu_de' => $m->title,
                'trang_thai' => $m->status === 'pending' ? 'Chờ tiếp nhận' : 'Đang sửa chữa',
            ])->toArray();
            $context['hop_dong_sap_het_han_30_ngay'] = $expiringContracts;
            $context['danh_sach_phong'] = $this->formatRooms($rooms);
        }

        // 3. QUẢN TRỊ VIÊN (ADMIN)
        elseif ($role === 'admin') {
            $totalUsers = User::count();
            $totalOwners = User::where('role', 'owner')->count();
            $totalTenants = User::where('role', 'tenant')->count();
            $inactiveUsers = User::where('status', 'inactive')->count();
            $unlockRequestsCount = User::where('status', 'inactive')->whereNotNull('unlock_requested_at')->count();
            $newUsersThisMonth = User::whereMonth('created_at', now()->month)->whereYear('created_at', now()->year)->count();

            $totalProperties = Property::count();
            $totalRooms = Room::count();
            $availableRooms = Room::where('status', 'available')->count();
            $rentedRooms = Room::where('status', 'rented')->count();
            $activeContracts = Contract::where('status', 'active')->count();

            $totalPosts = RentalPost::count();
            $publishedPosts = RentalPost::where('status', 'published')->count();
            $pendingPosts = RentalPost::where('status', 'pending')->count();
            $rejectedPosts = RentalPost::where('status', 'rejected')->count();

            $totalReports = PostReport::count();
            $pendingReports = PostReport::where('status', 'pending')->count();
            $investigatingReports = PostReport::where('status', 'investigating')->count();
            $resolvedReports = PostReport::where('status', 'resolved')->count();
            $dismissedReports = PostReport::where('status', 'dismissed')->count();

            $successPayments = Payment::where('status', 'success');
            $splitPayments = (clone $successPayments)->whereNotNull('platform_fee');

            $context['thong_ke_he_thong'] = [
                'tong_nguoi_dung' => $totalUsers,
                'so_chu_tro' => $totalOwners,
                'so_nguoi_thue' => $totalTenants,
                'tai_khoan_bi_khoa' => $inactiveUsers,
                'yeu_cau_xin_mo_khoa_cho_duyet' => $unlockRequestsCount,
                'thanh_vien_moi_thang_nay' => $newUsersThisMonth,
                'tong_khu_tro' => $totalProperties,
                'tong_so_phong' => $totalRooms,
                'phong_con_trong' => $availableRooms,
                'phong_da_thue' => $rentedRooms,
                'ty_le_lap_day_toan_san' => $totalRooms > 0 ? round(($rentedRooms / $totalRooms) * 100, 1) . '%' : '0%',
                'tong_hop_dong_dang_hieu_luc' => $activeContracts,
                'tong_tin_dang' => $totalPosts,
                'tin_dang_da_duyet' => $publishedPosts,
                'tin_dang_cho_duyet' => $pendingPosts,
                'tin_dang_bi_tu_choi' => $rejectedPosts,
                'tong_bao_cao_vi_pham' => $totalReports,
                'bao_cao_vi_pham_cho_xu_ly' => $pendingReports + $investigatingReports,
                'bao_cao_vi_pham_dang_xu_ly' => $investigatingReports,
                'bao_cao_da_giai_quyet' => $resolvedReports,
                'bao_cao_da_bac_bo' => $dismissedReports,
                'tong_gia_tri_giao_dich_thanh_cong' => number_format((float) (clone $successPayments)->sum('amount'), 0, ',', '.') . ' VNĐ',
                'doanh_thu_phi_nen_tang_da_thu' => number_format((float) (clone $splitPayments)->where('fee_payment_status', 'paid')->sum('platform_fee'), 0, ',', '.') . ' VNĐ',
                'phi_nen_tang_dang_cho_thu' => number_format((float) (clone $splitPayments)->where('fee_payment_status', 'pending')->sum('platform_fee'), 0, ',', '.') . ' VNĐ',
            ];

            $context['tin_dang_cho_duyet_moi_nhat'] = RentalPost::with('room.property.owner')
                ->where('status', 'pending')
                ->latest()
                ->limit(5)
                ->get()
                ->map(fn($p) => [
                    'tieu_de' => $p->title,
                    'chu_tro' => $p->room?->property?->owner?->name ?? 'Chủ trọ',
                    'phong' => $p->room?->name ?? '',
                ])->toArray();

            $context['bao_cao_vi_pham_cho_xu_ly_chi_tiet'] = PostReport::with(['rentalPost', 'reporter'])
                ->whereIn('status', ['pending', 'investigating'])
                ->latest()
                ->limit(5)
                ->get()
                ->map(fn($r) => [
                    'ma_bao_cao' => $r->report_code ?? ('RP-' . $r->id),
                    'tin_bi_to_cao' => $r->rentalPost?->title ?? 'Tin đăng',
                    'nguoi_bao_cao' => $r->reporter?->name ?? 'Người dùng',
                    'ly_do' => $r->reason ?? '',
                ])->toArray();
        }

        return $context;
    }

    /**
     * Format dữ liệu danh sách phòng sang cấu trúc rõ ràng
     */
    private function formatRooms($rooms): array
    {
        $statusMap = [
            'available' => 'Còn trống',
            'pending' => 'Chờ duyệt / Đang xử lý',
            'rented' => 'Đã cho thuê',
            'maintenance' => 'Đang sửa chữa / bảo trì',
            'hidden' => 'Đang ẩn',
        ];

        $typeMap = [
            'rooming_house' => 'Dãy trọ / Phòng trọ',
            'apartment' => 'Căn hộ mini / Chung cư mini',
            'house' => 'Nhà nguyên căn',
        ];

        return $rooms->map(function ($room) use ($statusMap, $typeMap) {
            $prop = $room->property;
            $owner = $prop?->owner;

            $fullAddress = collect([$prop?->address, $prop?->ward, $prop?->district])
                ->filter()
                ->implode(', ');

            $amenityList = $room->amenities && $room->amenities->isNotEmpty()
                ? $room->amenities->pluck('name')->implode(', ')
                : 'Tiện ích cơ bản';

            return [
                'id' => $room->id,
                'ma_phong' => $room->room_code ?? ('P-' . $room->id),
                'ten_phong' => $room->name,
                'gia_thue' => number_format((float) $room->price, 0, ',', '.') . ' VNĐ/tháng',
                'gia_thue_so' => (float) $room->price,
                'tien_coc' => number_format((float) $room->deposit, 0, ',', '.') . ' VNĐ',
                'dien_tich' => $room->area ? ($room->area . ' m²') : 'Chưa cập nhật',
                'so_nguoi_toi_da' => $room->max_people ? ($room->max_people . ' người') : 'Chưa cập nhật',
                'tang' => $room->floor ? ('Tầng ' . $room->floor) : 'Trệt / Chưa cập nhật',
                'trang_thai' => $statusMap[$room->status] ?? $room->status,
                'tien_ich' => $amenityList,
                'khu_tro' => $prop?->name ?? 'Chưa xác định',
                'loai_hinh' => $typeMap[$prop?->type] ?? ($prop?->type ?? 'Phòng trọ'),
                'dia_chi' => $fullAddress ?: 'Chưa cập nhật địa chỉ',
                'chu_tro' => $owner?->name ?? 'Ban quản lý',
                'sdt_chu_tro' => $owner?->phone ?? '',
                'mo_ta' => $room->description ? strip_tags($room->description) : '',
            ];
        })->toArray();
    }

    /**
     * Xử lý câu hỏi và tạo câu trả lời từ Gemini AI
     */
    public function answer(?User $user, string $message): string
    {
        $contextData = $this->buildContext($user);

        $contextJson = json_encode(
            $contextData,
            JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
        );

        $roleName = match($user?->role) {
            'owner' => 'Chủ trọ (quản lý khu trọ)',
            'admin' => 'Quản trị viên hệ thống (Admin)',
            default => 'Người tìm phòng / Khách thuê',
        };

        $userName = $user?->name ? "({$user->name})" : "";

        $systemPrompt = "
Bạn là trợ lý ảo AI thông minh, nhiệt tình và thân thiện của website quản lý phòng trọ 'Trọ Ơi'.
Người dùng đang trò chuyện: {$roleName} {$userName}.

Dữ liệu thực tế từ hệ thống (database MySQL đã được xác thực và lọc đúng quyền):
{$contextJson}

Nguyên tắc và hướng dẫn trả lời:
1. Luôn trả lời bằng tiếng Việt, giọng điệu niềm nở, lịch sự, tự nhiên và chuyên nghiệp.
2. Chỉ hỗ trợ đúng vai trò hiện tại, dựa trên dữ liệu đã cung cấp:
   - Người thuê: tìm phòng công khai, lọc và so sánh tối đa 3 phòng, xem phòng 360°, yêu thích, đặt lịch xem, xem hợp đồng và hóa đơn, thanh toán QR, gửi yêu cầu sửa chữa, đánh giá sau khi thuê và báo cáo tin đăng.
   - Chủ trọ: quản lý khu trọ, phòng và tin đăng; khách thuê, hợp đồng; dịch vụ và tiện ích; chốt điện nước, lập hóa đơn, theo dõi thanh toán/phí nền tảng; lịch xem phòng, sửa chữa, đánh giá và thông tin tổng quan.
   - Quản trị viên: quản lý tài khoản và yêu cầu mở khóa; duyệt tin đăng; xử lý báo cáo vi phạm; theo dõi thống kê toàn hệ thống về người dùng, khu trọ, phòng, hợp đồng, tin đăng, báo cáo và giao dịch/phí nền tảng.
3. Nếu được hỏi cách thao tác, hướng dẫn ngắn gọn theo đúng chức năng và tên mục trên website. Bạn chỉ tư vấn, không thể tự thay đổi dữ liệu, duyệt tin, thanh toán hay thực hiện thao tác thay người dùng.
4. Chỉ nêu số liệu có trong dữ liệu. Doanh thu chủ trọ là tổng giao dịch thành công trong tháng theo ngày thanh toán; báo cáo vi phạm cần xử lý gồm cả trạng thái chờ xử lý và đang xử lý. Danh sách phòng, lịch hẹn và công việc chi tiết có thể bị giới hạn số dòng, nên không suy diễn rằng không có dữ liệu chỉ vì không thấy trong danh sách.
5. Không tiết lộ dữ liệu cá nhân hoặc số liệu ngoài phạm vi vai trò: người thuê chỉ xem thông tin của chính họ và phòng đang được đăng công khai; chủ trọ chỉ xem dữ liệu khu trọ của mình; chỉ Admin mới được hỏi số liệu toàn hệ thống.
6. Nếu không đủ dữ liệu hoặc không tìm thấy phòng trong danh sách được cung cấp, hãy nói rõ giới hạn đó và gợi ý người dùng kiểm tra trang tương ứng; không tự đoán tình trạng, giá, khoản phải trả hay kết quả thao tác.
7. Trình bày ngắn gọn, dễ đọc; dùng gạch đầu dòng và in đậm khi giúp làm rõ ý.
";

        return $this->gemini->chat(
            $message,
            $systemPrompt
        );
    }
}

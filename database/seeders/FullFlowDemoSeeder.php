<?php

namespace Database\Seeders;

use App\Models\{Contract, Invoice, Property, RentalPost, Room, Service, User};
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class FullFlowDemoSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $account = fn ($email, $name, $role, $phone) => User::firstOrCreate(
                ['email' => $email],
                ['name' => $name, 'role' => $role, 'status' => 'active', 'phone' => $phone, 'password' => Hash::make('Demo12345!')]
            );
            $owner = $account('nguyenvanhung@gmail.com', 'Nguyễn Văn Hùng', 'owner', '0901234001');
            $tenant = $account('tranthimai@gmail.com', 'Trần Thị Mai', 'tenant', '0901234002');
            $visitor = $account('leminhtuan@gmail.com', 'Lê Minh Tuấn', 'tenant', '0901234003');
            $property = Property::firstOrCreate(['owner_id' => $owner->id, 'name' => 'Nhà trọ Bình An'], [
                'type' => 'rooming_house', 'address' => '123 Nguyễn Văn Quá, Quận 12, TP. Hồ Chí Minh',
                'district' => 'Quận 12', 'ward' => 'Đông Hưng Thuận', 'status' => 'active', 'description' => 'Khu trọ có chỗ để xe và giờ giấc tự do.',
            ]);
            foreach (['Wifi', 'Chỗ để xe', 'Camera an ninh'] as $name) {
                $amenity = \App\Models\Amenity::firstOrCreate(['name' => $name], ['status' => 'active']);
                DB::table('property_amenities')->insertOrIgnore([
                    'property_id' => $property->id, 'amenity_id' => $amenity->id,
                    'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            foreach ([['Điện','kWh',3500], ['Nước','m³',20000], ['Internet','tháng',100000]] as [$name, $unit, $price]) {
                $service = Service::firstOrCreate(['owner_id'=>$owner->id, 'name'=>$name], ['unit'=>$unit, 'price'=>$price, 'status'=>'active']);
                DB::table('property_services')->updateOrInsert(['property_id'=>$property->id,'service_id'=>$service->id], ['price'=>$price, 'status'=>'active', 'created_at'=>now(), 'updated_at'=>now()]);
            }
            $rooms = [];
            foreach ([101=>'rented', 102=>'available', 103=>'available', 104=>'available', 105=>'available'] as $number => $status) {
                $rooms[$number] = Room::firstOrCreate(['room_code'=>"BA-$number"], [
                    'property_id'=>$property->id, 'name'=>"Phòng $number", 'area'=>22, 'price'=>3000000, 'deposit'=>3000000,
                    'max_people'=>3, 'floor'=>1, 'status'=>$status, 'description'=>'Phòng thoáng mát, có chỗ để xe và giờ giấc tự do.',
                ]);
            }
            $posts = [];
            foreach ([102=>'published', 103=>'pending', 104=>'published', 105=>'hidden'] as $number => $status) {
                $posts[$number] = RentalPost::firstOrCreate(['room_id'=>$rooms[$number]->id], [
                    'title'=>"Cho thuê phòng $number", 'description'=>'Phòng thoáng, có chỗ để xe và giờ giấc tự do.',
                    'status'=>$status, 'published_at'=>$status === 'published' ? now() : null, 'expired_at'=>now()->addMonths(3),
                ]);
            }
            $contract = Contract::firstOrCreate(['contract_code'=>'BA-HD-101'], [
                'room_id'=>$rooms[101]->id, 'owner_id'=>$owner->id, 'tenant_id'=>$tenant->id,
                'start_date'=>'2026-10-30', 'end_date'=>'2027-10-30',
                'rent'=>3000000, 'deposit'=>3000000, 'payment_cycle'=>'monthly', 'status'=>'active',
                'signed_at'=>'2026-10-30 09:00:00', 'initial_electricity_reading'=>100, 'initial_water_reading'=>20,
            ]);
            $contract->members()->firstOrCreate(['identity_card'=>'079200009991'], ['name'=>'Trần Minh Bình', 'phone'=>'0901234004', 'relationship'=>'Bạn']);
            $invoice = Invoice::firstOrCreate(['invoice_code'=>'HDON-BA-101'], [
                'contract_id'=>$contract->id, 'billing_month'=>now()->startOfMonth()->toDateString(),
                'issue_date'=>now()->toDateString(), 'due_date'=>now()->addDays(10)->toDateString(),
                'subtotal'=>3000000, 'discount'=>0, 'total'=>3000000, 'status'=>'unpaid',
            ]);
            $invoice->items()->firstOrCreate(['type'=>'rent'], ['description'=>'Tiền thuê phòng', 'quantity'=>1, 'unit_price'=>3000000, 'amount'=>3000000]);
            DB::table('viewing_appointments')->updateOrInsert([
                'tenant_id'=>$visitor->id, 'room_id'=>$rooms[102]->id, 'appointment_date'=>now()->addDays(2)->toDateString(),
            ], [
                'appointment_time'=>'09:00:00', 'phone'=>$visitor->phone, 'message'=>'Mình muốn xem phòng, mong chủ trọ xác nhận lịch hẹn.',
                'status'=>'pending', 'created_at'=>now(), 'updated_at'=>now(),
            ]);
            DB::table('maintenance_requests')->updateOrInsert(['contract_id'=>$contract->id, 'title'=>'Vòi nước bị rỉ'], [
                'room_id'=>$rooms[101]->id, 'tenant_id'=>$tenant->id, 'description'=>'Nhờ chủ trọ kiểm tra vòi nước.',
                'priority'=>'medium', 'status'=>'pending', 'created_at'=>now(), 'updated_at'=>now(),
            ]);
            $posts[104]->reports()->firstOrCreate(['report_code'=>'BC-BA-104'], [
                'reporter_id'=>$visitor->id, 'reason'=>'price_mismatch', 'description'=>'Giá thuê trong tin cần được xác minh.',
                'status'=>'pending', 'action_taken'=>'none', 'publication_cycle'=>$posts[104]->publication_cycle ?? 0,
            ]);
        });
    }
}

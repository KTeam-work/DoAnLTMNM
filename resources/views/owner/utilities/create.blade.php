@extends('Layout.landlord')

@section('title', 'Quản lý chỉ số điện nước | Trọ Ơi')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/tv3/utilities/create.css') }}">
    <style>
        .source-hint {
            font-size: 11.5px;
            color: #0c2340;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .calc-feedback {
            font-size: 12px;
            font-weight: 700;
            margin-top: 5px;
            min-height: 18px;
        }
        .meter-type-btn {
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            background: #f8fafc;
            color: #475569;
            transition: all 0.2s ease;
        }
        .meter-type-btn.active {
            background: #e8f5e9;
            color: #1b5e20;
            border-color: #81c784 !important;
            box-shadow: 0 0 0 1px #81c784;
        }
        #scan-dropzone:hover {
            border-color: #198754 !important;
            background: #f0fdf4 !important;
        }
        .highlight-success {
            animation: pulseGreen 1.2s ease;
        }
        @keyframes pulseGreen {
            0% { border-color: #198754; box-shadow: 0 0 0 3px rgba(25, 135, 84, 0.3); }
            100% { border-color: initial; box-shadow: none; }
        }
    </style>
@endpush

@section('content')

@php
    $eOldVal = old('electricity_old', $reading?->electricity_old ?? ($initialPrevious['electricity_old'] ?? 0));
    $wOldVal = old('water_old', $reading?->water_old ?? ($initialPrevious['water_old'] ?? 0));
    $ePriceVal = old('electricity_price', $reading?->electricity_price ?? ($initialPrevious['electricity_price'] ?? 3500));
    $wPriceVal = old('water_price', $reading?->water_price ?? ($initialPrevious['water_price'] ?? 20000));
    if ($ePriceVal > 0 && $ePriceVal < 1000) {
        $ePriceVal = (float)$ePriceVal * 1000;
    }
    if ($wPriceVal > 0 && $wPriceVal < 1000) {
        $wPriceVal = (float)$wPriceVal * 1000;
    }
    $sourceVal = $reading ? 'Bản ghi hiện tại' : ($initialPrevious['source'] ?? 'Tự động từ hệ thống');
    $alreadyExists = ! $reading && ($initialPrevious['already_exists'] ?? false);
    $hasActualReadingDate = filled($prefillDate) && $prefillDate <= $today;
    $inputsLocked = !$reading && (!$rooms->contains('id', (int) $prefillRoomId) || !$hasActualReadingDate || $alreadyExists || !empty($initialPrevious['cycle_error']));
    $existingId = $initialPrevious['existing_id'] ?? null;
    $existingMonth = $initialPrevious['existing_month'] ?? null;
@endphp

<div class="page-wrap">

    <!-- HEADER -->
    <div class="page-header">
        <div>
            <h2 class="page-title">{{ $reading ? 'Cập nhật chỉ số điện nước' : 'Ghi chỉ số điện nước' }}</h2>
            <div class="page-desc">
                <a href="{{ route('owner.utilities.index') }}" style="color: var(--green, #20584f); text-decoration: none; font-weight: 600;">Điện nước</a>
                <span> / {{ $reading ? 'Cập nhật' : 'Ghi mới' }}</span>
            </div>
        </div>

        <div class="header-actions d-flex gap-2">
            <a href="{{ route('owner.utilities.index', array_filter(['month' => $prefillMonth])) }}" class="btn-outline-brand">
                Quay lại
            </a>
            <button type="button" id="btn-submit-reading" class="btn-brand" @disabled($inputsLocked) onclick="document.getElementById('readingForm').requestSubmit()">
                {{ $reading ? 'Cập nhật' : 'Lưu chỉ số' }}
            </button>
        </div>
    </div>

    <!-- FORM START -->
    @if(isset($errors) && $errors->any())
        <div class="alert alert-danger mb-3">
            <ul class="mb-0">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger mb-3">{{ session('error') }}</div>
    @endif
    @if(session('success'))
        <div class="alert alert-success mb-3">{{ session('success') }}</div>
    @endif
    <form id="readingForm" method="POST" action="{{ $reading ? route('owner.utilities.update', $reading) : route('owner.utilities.store') }}">
        @csrf
        @if($reading)
            @method('PUT')
        @endif
        <div class="form-grid">

            <!-- COT TRAI -->
            <div class="col-left">

                <!-- PHONG + THANG -->
                <div class="card">
                    <div class="card-header">
                        Phòng &amp; kỳ ghi
                    </div>

                    @if($reading)
                        <div class="row-2">
                            <div class="form-group">
                                <label>Phòng đang thuê <span>*</span></label>
                                <input type="text" class="custom-input" value="{{ $reading->room->name ?? '' }} · {{ $reading->room->property->name ?? '' }} (Khách: {{ $reading->room->contracts->first()?->tenant?->name ?? 'Đang thuê' }})" disabled style="background-color: #f1f5f9; cursor: not-allowed; color: #475569;" title="Cố định phòng khi chỉnh sửa">
                                <input type="hidden" name="room_id" value="{{ $reading->room_id }}">
                                <input type="hidden" name="id" value="{{ $reading->id }}">
                            </div>
                            <div class="form-group">
                                <label>Tháng ghi chỉ số <span>*</span></label>
                                <input type="text" class="custom-input" value="Tháng {{ \Carbon\Carbon::parse($reading->month)->format('m/Y') }}" readonly tabindex="-1" style="background-color: #f1f5f9; cursor: not-allowed; color: #475569; font-weight: 600;" title="Cố định kỳ tháng khi chỉnh sửa">
                                <input type="hidden" name="month" value="{{ \Carbon\Carbon::parse($reading->month)->format('Y-m') }}">
                            </div>
                        </div>
                    @else
                        <div class="row-3">
                            <div class="form-group">
                                <label>Khu trọ / Nhà trọ</label>
                                <select id="filter-property" class="custom-input">
                                    <option value="">-- Tất cả khu trọ ({{ $properties->count() }}) --</option>
                                    @foreach($properties as $property)
                                        <option value="{{ $property->id }}" @selected((string)$selectedPropertyId === (string)$property->id)>{{ $property->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Phòng đang thuê <span>*</span></label>
                                <select name="room_id" id="select-room" class="custom-input" required {{ $rooms->isEmpty() ? 'disabled' : '' }}>
                                    @if($rooms->isEmpty())
                                        <option value="" disabled selected>-- Không có phòng có hợp đồng hiệu lực --</option>
                                    @else
                                        <option value="">-- Chọn phòng đang thuê ({{ $rooms->count() }} phòng) --</option>
                                        @php
                                            $groupedRooms = $rooms->groupBy(fn($r) => $r->property->name ?? 'Khác');
                                        @endphp
                                        @foreach($groupedRooms as $propName => $propRooms)
                                            <optgroup label="Khu: {{ $propName }}" data-prop-id="{{ $propRooms->first()->property_id }}">
                                                @foreach($propRooms as $room)
                                                    @php
                                                        $activeContract = $room->contracts->first();
                                                        $tenantName = $activeContract?->tenant?->name ?? 'Đang thuê';
                                                    @endphp
                                                    <option value="{{ $room->id }}" data-property-id="{{ $room->property_id }}" data-scheduled-date="{{ $scheduledDates[$room->id] ?? '' }}" @selected((string) $prefillRoomId === (string) $room->id)>
                                                        {{ $room->name }} · {{ $room->property->name ?? '' }} (Khách: {{ $tenantName }})
                                                    </option>
                                                @endforeach
                                            </optgroup>
                                        @endforeach
                                    @endif
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="input-reading-date">Ngày đọc công tơ thực tế <span>*</span></label>
                                <input type="date" name="reading_date" id="input-reading-date" class="custom-input" value="{{ $prefillDate }}" data-today="{{ $today }}" required>
                                <small class="text-muted">Chọn đúng ngày đã đọc công tơ nếu đọc sớm hoặc muộn. Được ghi từ 3 ngày trước ngày chốt dự kiến đến trước ngày chốt kỳ sau.</small>
                            </div>
                        </div>
                    @endif

                    @if($reading && $reading->invoice()->exists())
                        <div class="alert alert-warning align-items-center mt-2 mb-0" style="background: #fff8e6; border: 1px solid #ffd591; color: #873800; border-radius: 12px; padding: 10px 14px; font-size: 12px;">
                            Lưu ý: Chỉ số này đã được dùng để lập Hóa đơn <strong>#{{ $reading->invoice->invoice_code }}</strong>.
                        </div>
                    @endif

                    @if($rooms->isEmpty() && !$reading)
                        <div class="alert alert-success align-items-center mt-3 mb-0" style="background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; border-radius: 12px; padding: 12px 16px;">
                            Chưa có phòng nào có hợp đồng đang hiệu lực trong nhà trọ đã chọn.
                        </div>
                    @endif

                    <div id="cycle-billing-context" class="form-text mt-2" @if(empty($initialPrevious['scheduled_date'])) hidden @endif>
                        @if(!empty($initialPrevious['scheduled_date']))
                            Hóa đơn tháng {{ \Carbon\Carbon::parse($initialPrevious['billing_month'])->format('m/Y') }} ·
                            Chốt dự kiến {{ \Carbon\Carbon::parse($initialPrevious['scheduled_date'])->format('d/m/Y') }}
                            @if($hasActualReadingDate)
                                · Đọc công tơ ngày {{ \Carbon\Carbon::parse($initialPrevious['period_end'])->format('d/m/Y') }}
                            @endif
                        @endif
                    </div>
                    <div id="cycle-period" class="form-text mt-2" @if(!$reading?->period_start && (!$hasActualReadingDate || empty($initialPrevious['period_start']))) hidden @endif>
                        @if($reading?->period_start && $reading?->period_end)
                            Kỳ sử dụng: {{ $reading->period_start->format('d/m/Y') }} – {{ $reading->period_end->format('d/m/Y') }}
                        @elseif($hasActualReadingDate && !empty($initialPrevious['period_start']))
                            Kỳ sử dụng: {{ \Carbon\Carbon::parse($initialPrevious['period_start'])->format('d/m/Y') }} – {{ \Carbon\Carbon::parse($initialPrevious['period_end'])->format('d/m/Y') }}
                        @endif
                    </div>
                    <div id="cycle-error" class="alert alert-warning mt-2 mb-0" {{ empty($initialPrevious['cycle_error']) ? 'hidden' : '' }}>{{ $initialPrevious['cycle_error'] ?? '' }}</div>
                    <a id="termination-link" class="btn btn-outline-primary mt-2" href="{{ !empty($initialPrevious['contract_id']) ? route('owner.contracts.show', $initialPrevious['contract_id']) : '#' }}" {{ empty($initialPrevious['termination_required']) ? 'hidden' : '' }}>Xem hợp đồng để xử lý thanh lý</a>
                    @if(!$reading)
                        <div id="legacy-date-group" class="form-group mt-2" {{ empty($initialPrevious['needs_previous_date']) ? 'hidden' : '' }}>
                            <label for="previous-reading-date">Ngày chốt thực tế của kỳ cũ <span>*</span></label>
                            <input type="date" id="previous-reading-date" name="previous_reading_date" class="custom-input" value="{{ old('previous_reading_date') }}">
                            <small class="text-muted">Ngày chốt của bản ghi cũ chưa được xác nhận. Kiểm tra và nhập ngày thực tế để tính kỳ mới.</small>
                        </div>
                    @endif

                    <!-- CANH BAO TRUNG KY -->
                    <div id="duplicate-warning" class="alert alert-warning align-items-center justify-content-between mt-2 mb-0" style="display: {{ $alreadyExists ? 'flex' : 'none' }}; background: #fff8e6; border: 1px solid #ffd591; color: #873800; border-radius: 12px; padding: 12px 16px;">
                        <div>Phòng này đã có chỉ số tháng <strong id="duplicate-month">{{ $existingMonth ?? '' }}</strong> rồi!</div>
                        <a id="duplicate-edit-link" href="{{ $existingId ? route('owner.utilities.create', ['id' => $existingId]) : '#' }}" class="btn-brand" style="padding: 6px 14px; font-size: 12px; text-decoration: none;">Sửa bản ghi đó</a>
                    </div>
                </div>

                <!-- DIEN -->
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <div>Chỉ số điện</div>
                        <span class="source-hint" id="e-source-text">Nguồn: {{ $sourceVal }}</span>
                    </div>

                    <div class="row-3">
                        <div class="form-group">
                            <label>Chỉ số cũ <small class="text-muted fw-normal">(Cố định)</small></label>
                            <input type="number" step="0.01" min="0" name="electricity_old" id="electricity_old" class="custom-input" value="{{ $eOldVal }}" placeholder="Tự động từ CSDL" readonly tabindex="-1" style="background-color: #f1f5f9; cursor: not-allowed; color: #475569;">
                        </div>
                        <div class="form-group">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="mb-0">Chỉ số mới <span>*</span></label>
                                <button type="button" data-reading-scan class="btn btn-sm btn-outline-success border-0 p-0 text-decoration-none" style="font-size: 11.5px; font-weight: 600;" onclick="triggerScanFor('electricity')" {{ $inputsLocked ? 'disabled' : '' }}>Quét từ ảnh</button>
                            </div>
                            <input type="number" step="0.01" min="0" name="electricity_new" id="electricity_new" class="custom-input" value="{{ old('electricity_new', $reading?->electricity_new) }}" placeholder="Nhập số mới..." {{ $inputsLocked ? 'disabled' : '' }} required autofocus>
                            <div id="e-calc-feedback" class="calc-feedback"></div>
                        </div>
                        <div class="form-group">
                            <label>Đơn giá (đ/kWh) <small class="text-muted fw-normal">(Cố định)</small> <span>*</span></label>
                            <input type="number" step="0.01" min="0" name="electricity_price" id="electricity_price" class="custom-input" value="{{ $ePriceVal }}" required readonly tabindex="-1" style="background-color: #f1f5f9; cursor: not-allowed; color: #475569;">
                        </div>
                    </div>
                </div>

                <!-- NUOC -->
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <div>Chỉ số nước</div>
                        <span class="source-hint" id="w-source-text">Nguồn: {{ $sourceVal }}</span>
                    </div>

                    <div class="row-3">
                        <div class="form-group">
                            <label>Chỉ số cũ <small class="text-muted fw-normal">(Cố định)</small></label>
                            <input type="number" step="0.01" min="0" name="water_old" id="water_old" class="custom-input" value="{{ $wOldVal }}" placeholder="Tự động từ CSDL" readonly tabindex="-1" style="background-color: #f1f5f9; cursor: not-allowed; color: #475569;">
                        </div>
                        <div class="form-group">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="mb-0">Chỉ số mới <span>*</span></label>
                                <button type="button" data-reading-scan class="btn btn-sm btn-outline-success border-0 p-0 text-decoration-none" style="font-size: 11.5px; font-weight: 600;" onclick="triggerScanFor('water')" {{ $inputsLocked ? 'disabled' : '' }}>Quét từ ảnh</button>
                            </div>
                            <input type="number" step="0.01" min="0" name="water_new" id="water_new" class="custom-input" value="{{ old('water_new', $reading?->water_new) }}" placeholder="Nhập số mới..." {{ $inputsLocked ? 'disabled' : '' }} required>
                            <div id="w-calc-feedback" class="calc-feedback"></div>
                        </div>
                        <div class="form-group">
                            <label>Đơn giá (đ/m³) <small class="text-muted fw-normal">(Cố định)</small> <span>*</span></label>
                            <input type="number" step="0.01" min="0" name="water_price" id="water_price" class="custom-input" value="{{ $wPriceVal }}" required readonly tabindex="-1" style="background-color: #f1f5f9; cursor: not-allowed; color: #475569;">
                        </div>
                    </div>
                </div>

                <div class="mt-3 d-flex justify-content-end gap-2">
                    <a href="{{ route('owner.utilities.index', array_filter(['month' => $prefillMonth])) }}" class="btn-outline-brand">
                        Quay lại
                    </a>
                    <button type="submit" id="btn-submit-reading-bottom" class="btn-brand" @disabled($inputsLocked)>
                        {{ $reading ? 'Cập nhật' : 'Lưu chỉ số' }}
                    </button>
                </div>

            </div>

            <!-- COT PHAI: TAM TINH & AI SUGGESTION -->
            <div class="col-right">

                <!-- BANG TAM TINH CHI PHI -->
                <div class="card" style="border-top: 4px solid var(--green);">
                    <div class="card-header">
                        Tạm tính hóa đơn
                    </div>
                    <div style="font-size: 13.5px;">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span>Điện tiêu thụ:</span>
                            <span id="summary-e-diff" style="font-weight: 700;">0 kWh</span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center text-muted small mb-2 ps-3">
                            <span>Đơn giá:</span>
                            <span id="summary-e-rate">0đ / kWh</span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <span class="text-muted">Tiền điện:</span>
                            <strong id="summary-e-money" style="color: var(--green-dark);">0đ</strong>
                        </div>

                        <hr style="border: 0; border-top: 1px dashed var(--border); margin: 12px 0;">

                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span>Nước tiêu thụ:</span>
                            <span id="summary-w-diff" style="font-weight: 700;">0 m³</span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center text-muted small mb-2 ps-3">
                            <span>Đơn giá:</span>
                            <span id="summary-w-rate">0đ / m³</span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <span class="text-muted">Tiền nước:</span>
                            <strong id="summary-w-money" style="color: var(--green-dark);">0đ</strong>
                        </div>

                        <div class="p-3 mt-3" style="background: var(--green-soft); border-radius: 12px; border: 1px solid rgba(32,88,79,0.15);">
                            <div class="d-flex justify-content-between align-items-center">
                                <span style="font-weight: 800; color: var(--green-dark); font-size: 13px;">TỔNG TẠM TÍNH:</span>
                                <strong id="summary-grand-total" style="font-size: 20px; color: var(--green-dark); font-weight: 900;">0đ</strong>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- QUÉT CHỈ SỐ TỪ ẢNH CHỤP CÔNG TƠ -->
                <div class="card" style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px;">
                    <div class="card-header d-flex justify-content-between align-items-center" style="background: #f8fafc; border-bottom: 1px solid #e2e8f0; border-radius: 14px 14px 0 0; padding: 12px 18px;">
                        <div class="d-flex align-items-center gap-2">
                            <strong style="color: #1e293b; font-size: 14px;">Quét chỉ số từ ảnh chụp</strong>
                        </div>
                        <span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1" style="font-size: 11px;">Tự động nhận diện</span>
                    </div>

                    <fieldset id="scan-controls" {{ $inputsLocked ? 'disabled' : '' }} style="padding: 16px; font-size: 13px; color: #475569; {{ $inputsLocked ? 'opacity: .5;' : '' }}">
                        <p class="mb-3" style="line-height: 1.5; color: #64748b; font-size: 12.5px;">
                            Chụp hoặc tải ảnh mặt đồng hồ điện/nước. Hệ thống tự động nhận diện chữ số và điền vào ô tương ứng.
                        </p>

                        <!-- CHỌN LOẠI CÔNG TƠ -->
                        <div class="mb-3">
                            <label class="form-label mb-1" style="font-size: 12px; font-weight: 600; color: #334155;">Loại công tơ:</label>
                            <div class="d-flex gap-2">
                                <label class="meter-type-btn flex-fill text-center p-2 rounded-2 border active" id="type-opt-e" onclick="setScanType('electricity')">
                                    <input type="radio" name="scan_type" value="electricity" checked class="d-none">
                                    Điện (kWh)
                                </label>
                                <label class="meter-type-btn flex-fill text-center p-2 rounded-2 border" id="type-opt-w" onclick="setScanType('water')">
                                    <input type="radio" name="scan_type" value="water" class="d-none">
                                    Nước (m³)
                                </label>
                            </div>
                        </div>

                        <!-- KHU VỰC CHỌN ẢNH -->
                        <input type="file" id="scan-file-input" accept="image/*" class="d-none">

                        <div id="scan-dropzone" class="p-3 text-center rounded-3 border border-2 border-dashed" style="background: #f8fafc; border-color: #cbd5e1; cursor: pointer; transition: all 0.2s ease;">
                            <div id="dropzone-empty-state">
                                <div style="font-weight: 600; color: #1e293b; font-size: 13px;">Bấm để chọn hoặc chụp ảnh</div>
                                <div class="text-muted" style="font-size: 11px; margin-top: 2px;">Hỗ trợ JPG, PNG, WEBP (tối đa 10MB)</div>
                            </div>

                            <div id="dropzone-preview-state" class="d-none">
                                <img id="scan-preview-img" src="" alt="Ảnh công tơ" style="max-height: 130px; max-width: 100%; border-radius: 8px; object-fit: contain; box-shadow: 0 2px 6px rgba(0,0,0,0.1);" class="mb-2">
                                <div id="scan-file-name" class="fw-semibold text-truncate small" style="max-width: 200px; margin: 0 auto; color: #1e293b;"></div>
                                <div class="mt-2 d-flex justify-content-center gap-2">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="resetScanZone(event)" style="font-size: 11px;">Đổi ảnh</button>
                                    <button type="button" class="btn btn-sm btn-success" id="btn-start-scan" onclick="startMeterScan(event)" style="font-size: 11px; font-weight: 600;">Bắt đầu quét</button>
                                </div>
                            </div>
                        </div>

                        <!-- LOADING SPINNER -->
                        <div id="scan-loading" class="text-center py-3 d-none">
                            <div class="spinner-border spinner-border-sm text-success" role="status" style="width: 22px; height: 22px;"></div>
                            <div class="mt-2 fw-semibold text-dark" style="font-size: 12.5px;">Đang phân tích hình ảnh công tơ...</div>
                            <div class="text-muted small" style="font-size: 11px;">Vui lòng chờ trong giây lát</div>
                        </div>

                        <!-- KẾT QUẢ QUÉT -->
                        <div id="scan-result-alert" class="mt-3 p-2 rounded-2 d-none" style="font-size: 12px;"></div>

                    </fieldset>
                </div>
            </div>

        </div>
    </form>
    <!-- FORM END -->

</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const isEditing = {{ $reading ? 'true' : 'false' }};
    const selectRoom = document.getElementById('select-room');
    const inputDate = document.getElementById('input-reading-date');
    const today = inputDate?.dataset.today;
    const legacyDate = document.getElementById('previous-reading-date');
    const legacyGroup = document.getElementById('legacy-date-group');
    const inputEOld = document.getElementById('electricity_old');
    const inputENew = document.getElementById('electricity_new');
    const inputEPrice = document.getElementById('electricity_price');
    const inputWOld = document.getElementById('water_old');
    const inputWNew = document.getElementById('water_new');
    const inputWPrice = document.getElementById('water_price');

    const duplicateWarning = document.getElementById('duplicate-warning');
    const cyclePeriod = document.getElementById('cycle-period');
    const cycleBillingContext = document.getElementById('cycle-billing-context');
    const cycleError = document.getElementById('cycle-error');
    const terminationLink = document.getElementById('termination-link');
    const submitReading = document.getElementById('btn-submit-reading');
    const submitReadingBottom = document.getElementById('btn-submit-reading-bottom');
    const scanControls = document.getElementById('scan-controls');
    let readingLocked = {{ $inputsLocked ? 'true' : 'false' }};
    let readingRoomId = selectRoom?.value;
    let readingVersion = 0;
    let previousRequest = null;
    const duplicateMonthSpan = document.getElementById('duplicate-month');
    const duplicateEditLink = document.getElementById('duplicate-edit-link');

    const eSourceText = document.getElementById('e-source-text');
    const wSourceText = document.getElementById('w-source-text');
    const eCalcFeedback = document.getElementById('e-calc-feedback');
    const wCalcFeedback = document.getElementById('w-calc-feedback');

    const summaryEDiff = document.getElementById('summary-e-diff');
    const summaryERate = document.getElementById('summary-e-rate');
    const summaryEMoney = document.getElementById('summary-e-money');
    const summaryWDiff = document.getElementById('summary-w-diff');
    const summaryWRate = document.getElementById('summary-w-rate');
    const summaryWMoney = document.getElementById('summary-w-money');
    const summaryGrandTotal = document.getElementById('summary-grand-total');

    function formatNumber(num) {
        return new Intl.NumberFormat('vi-VN').format(Math.round(num));
    }

    function calculate() {
        const eOld = parseFloat(inputEOld?.value) || 0;
        const eNewVal = inputENew?.value;
        const eNew = (eNewVal !== '' && eNewVal !== null && eNewVal !== undefined) ? parseFloat(eNewVal) : null;
        let ePrice = parseFloat(inputEPrice?.value) || 0;
        if (ePrice > 0 && ePrice < 1000) {
            ePrice = ePrice * 1000;
        }

        const wOld = parseFloat(inputWOld?.value) || 0;
        const wNewVal = inputWNew?.value;
        const wNew = (wNewVal !== '' && wNewVal !== null && wNewVal !== undefined) ? parseFloat(wNewVal) : null;
        let wPrice = parseFloat(inputWPrice?.value) || 0;
        if (wPrice > 0 && wPrice < 1000) {
            wPrice = wPrice * 1000;
        }

        let eDiff = 0;
        let eMoney = 0;
        if (eNew !== null && !isNaN(eNew)) {
            eDiff = eNew - eOld;
            if (eDiff < 0) {
                if (eCalcFeedback) eCalcFeedback.innerHTML = `<span style="color: #dc3545;">Chỉ số mới (${eNew}) nhỏ hơn chỉ số cũ (${eOld})!</span>`;
            } else {
                eMoney = eDiff * ePrice;
                if (eCalcFeedback) eCalcFeedback.innerHTML = `<span style="color: var(--green);">Tiêu thụ: ${formatNumber(eDiff)} kWh (${formatNumber(eMoney)}đ)</span>`;
            }
        } else {
            if (eCalcFeedback) eCalcFeedback.innerHTML = '';
        }

        let wDiff = 0;
        let wMoney = 0;
        if (wNew !== null && !isNaN(wNew)) {
            wDiff = wNew - wOld;
            if (wDiff < 0) {
                if (wCalcFeedback) wCalcFeedback.innerHTML = `<span style="color: #dc3545;">Chỉ số mới (${wNew}) nhỏ hơn chỉ số cũ (${wOld})!</span>`;
            } else {
                wMoney = wDiff * wPrice;
                if (wCalcFeedback) wCalcFeedback.innerHTML = `<span style="color: var(--green);">Tiêu thụ: ${formatNumber(wDiff)} m³ (${formatNumber(wMoney)}đ)</span>`;
            }
        } else {
            if (wCalcFeedback) wCalcFeedback.innerHTML = '';
        }

        if (summaryEDiff) summaryEDiff.textContent = `${formatNumber(Math.max(0, eDiff))} kWh`;
        if (summaryERate) summaryERate.textContent = `${formatNumber(ePrice)}đ / kWh`;
        if (summaryEMoney) summaryEMoney.textContent = `${formatNumber(eMoney)}đ`;

        if (summaryWDiff) summaryWDiff.textContent = `${formatNumber(Math.max(0, wDiff))} m³`;
        if (summaryWRate) summaryWRate.textContent = `${formatNumber(wPrice)}đ / m³`;
        if (summaryWMoney) summaryWMoney.textContent = `${formatNumber(wMoney)}đ`;

        if (summaryGrandTotal) summaryGrandTotal.textContent = `${formatNumber(eMoney + wMoney)}đ`;
    }

    function setReadingLocked(locked) {
        readingLocked = locked;
        [inputENew, inputWNew, submitReading, submitReadingBottom, scanControls, ...document.querySelectorAll('[data-reading-scan]')]
            .forEach(element => { if (element) element.disabled = locked; });
        if (scanControls) scanControls.style.opacity = locked ? '.5' : '';
        if (locked) document.getElementById('scan-loading')?.classList.add('d-none');
    }

    document.getElementById('readingForm')?.addEventListener('submit', event => {
        if (readingLocked) event.preventDefault();
    });

    function fetchPrevious() {
        if (isEditing || !selectRoom || !inputDate) return;
        readingVersion++;
        if (previousRequest) previousRequest.abort();
        const roomId = selectRoom.value;
        if (roomId !== readingRoomId) {
            readingRoomId = roomId;
            if (inputENew) inputENew.value = '';
            if (inputWNew) inputWNew.value = '';
            window.resetScanZone?.();
            calculate();
        }
        setReadingLocked(true);
        const date = inputDate.value;
        const hasActualReadingDate = Boolean(date && date <= today);
        if (cycleBillingContext) cycleBillingContext.hidden = true;
        if (cyclePeriod) cyclePeriod.hidden = true;
        if (!roomId) return;

        previousRequest = new AbortController();

        const params = new URLSearchParams({ room_id: roomId, reading_date: date || today });
        if (legacyDate && legacyDate.value) params.set('previous_reading_date', legacyDate.value);
        fetch(`{{ route('owner.utilities.previous-reading') }}?${params}`, { signal: previousRequest.signal })
            .then(res => { if (!res.ok) throw new Error('Không tải được kỳ điện nước'); return res.json(); })
            .then(data => {
                const formatDate = value => value.split('-').reverse().join('/');
                if (cycleBillingContext && data.billing_month && data.scheduled_date && data.period_end) {
                    const [year, month] = data.billing_month.split('-');
                    const schedule = `Hóa đơn tháng ${month}/${year} · Chốt dự kiến ${formatDate(data.scheduled_date)}`;
                    cycleBillingContext.textContent = hasActualReadingDate ? `${schedule} · Đọc công tơ ngày ${formatDate(data.period_end)}` : schedule;
                    cycleBillingContext.hidden = false;
                }
                if (cyclePeriod) {
                    cyclePeriod.hidden = !hasActualReadingDate || !data.period_start || !data.period_end;
                    if (!cyclePeriod.hidden) cyclePeriod.textContent = `Kỳ sử dụng: ${formatDate(data.period_start)} – ${formatDate(data.period_end)}`;
                }
                if (cycleError) { cycleError.hidden = !data.cycle_error; cycleError.textContent = data.cycle_error || ''; }
                if (terminationLink) {
                    terminationLink.hidden = !data.termination_required;
                    if (data.contract_id) terminationLink.href = `{{ url('/owner/contracts') }}/${encodeURIComponent(data.contract_id)}`;
                }
                if (legacyGroup) legacyGroup.hidden = !data.needs_previous_date;
                if (legacyDate) legacyDate.required = Boolean(data.needs_previous_date);
                setReadingLocked(Boolean(!hasActualReadingDate || data.cycle_error || data.already_exists));
                if (data.electricity_old !== undefined) {
                    if (inputEOld) inputEOld.value = data.electricity_old;
                    if (inputWOld) inputWOld.value = data.water_old;
                    if (eSourceText) eSourceText.textContent = `Nguồn: ${data.source}`;
                    if (wSourceText) wSourceText.textContent = `Nguồn: ${data.source}`;

                    if (data.electricity_price !== undefined && inputEPrice) {
                        let ep = parseFloat(data.electricity_price) || 0;
                        if (ep > 0 && ep < 1000) ep *= 1000;
                        inputEPrice.value = ep;
                    }
                    if (data.water_price !== undefined && inputWPrice) {
                        let wp = parseFloat(data.water_price) || 0;
                        if (wp > 0 && wp < 1000) wp *= 1000;
                        inputWPrice.value = wp;
                    }
                }

                if (duplicateWarning) {
                    if (data.already_exists) {
                        duplicateWarning.style.display = 'flex';
                        if (duplicateMonthSpan) duplicateMonthSpan.textContent = data.existing_month || date.slice(0, 7);
                        if (duplicateEditLink) duplicateEditLink.href = `{{ route('owner.utilities.create') }}?id=${data.existing_id}`;
                    } else {
                        duplicateWarning.style.display = 'none';
                    }
                }

                calculate();
            })
            .catch(err => {
                if (err.name === 'AbortError') return;
                if (cycleError) { cycleError.hidden = false; cycleError.textContent = 'Không thể tải kỳ điện nước. Vui lòng thử lại.'; }
            });
    }

    const filterProperty = document.getElementById('filter-property');
    if (filterProperty && selectRoom) {
        filterProperty.addEventListener('change', function() {
            const selectedPropId = this.value;
            const optgroups = selectRoom.querySelectorAll('optgroup');
            const options = selectRoom.querySelectorAll('option[data-property-id]');

            optgroups.forEach(og => {
                const propId = og.getAttribute('data-prop-id');
                if (!selectedPropId || propId === selectedPropId) {
                    og.style.display = '';
                } else {
                    og.style.display = 'none';
                }
            });

            let firstVisibleRoom = null;
            options.forEach(opt => {
                const propId = opt.getAttribute('data-property-id');
                if (!selectedPropId || propId === selectedPropId) {
                    opt.style.display = '';
                    opt.disabled = false;
                    if (!firstVisibleRoom) firstVisibleRoom = opt.value;
                } else {
                    opt.style.display = 'none';
                    opt.disabled = true;
                }
            });

            const currentSelectedOpt = selectRoom.options[selectRoom.selectedIndex];
            if (currentSelectedOpt && currentSelectedOpt.disabled) {
                selectRoom.value = firstVisibleRoom || '';
            } else if (!selectRoom.value && firstVisibleRoom) {
                selectRoom.value = firstVisibleRoom;
            }

            resetReadingDates();
            fetchPrevious();
        });
    }

    function resetReadingDates() {
        if (isEditing || !selectRoom || !inputDate) return;
        const scheduled = selectRoom.selectedOptions[0]?.dataset.scheduledDate;
        inputDate.value = scheduled && scheduled >= today ? scheduled : '';
        if (legacyDate) legacyDate.value = '';
    }
    if (selectRoom) selectRoom.addEventListener('change', () => { resetReadingDates(); fetchPrevious(); });
    if (inputDate) inputDate.addEventListener('input', fetchPrevious);
    if (inputDate) inputDate.addEventListener('change', fetchPrevious);
    if (legacyDate) legacyDate.addEventListener('change', fetchPrevious);

    function normalizePrice(input) {
        if (!input) return;
        let v = parseFloat(input.value) || 0;
        if (v > 0 && v < 1000) {
            input.value = Math.round(v * 1000);
            calculate();
        }
    }
    if (inputEPrice) inputEPrice.addEventListener('blur', () => normalizePrice(inputEPrice));
    if (inputWPrice) inputWPrice.addEventListener('blur', () => normalizePrice(inputWPrice));

    [inputEOld, inputENew, inputEPrice, inputWOld, inputWNew, inputWPrice].forEach(input => {
        if (input) {
            input.addEventListener('input', calculate);
        }
    });

    calculate();

    // ===== BỘ NHẬN DIỆN CHỈ SỐ CÔNG TƠ TỰ ĐỘNG TỪ ẢNH =====
    let currentScanType = 'electricity';
    let selectedScanFile = null;

    const typeOptE = document.getElementById('type-opt-e');
    const typeOptW = document.getElementById('type-opt-w');
    const scanFileInput = document.getElementById('scan-file-input');
    const scanDropzone = document.getElementById('scan-dropzone');
    const dropzoneEmpty = document.getElementById('dropzone-empty-state');
    const dropzonePreview = document.getElementById('dropzone-preview-state');
    const scanPreviewImg = document.getElementById('scan-preview-img');
    const scanFileName = document.getElementById('scan-file-name');
    const scanLoading = document.getElementById('scan-loading');
    const scanResultAlert = document.getElementById('scan-result-alert');

    window.setScanType = function (type) {
        if (readingLocked) return;
        currentScanType = type;
        if (type === 'electricity') {
            typeOptE?.classList.add('active');
            typeOptW?.classList.remove('active');
        } else {
            typeOptW?.classList.add('active');
            typeOptE?.classList.remove('active');
        }
    };

    window.triggerScanFor = function (type) {
        if (readingLocked) return;
        window.setScanType(type);
        scanFileInput?.click();
    };

    window.resetScanZone = function (e) {
        if (e) e.stopPropagation();
        selectedScanFile = null;
        if (scanFileInput) scanFileInput.value = '';
        if (dropzoneEmpty) dropzoneEmpty.classList.remove('d-none');
        if (dropzonePreview) dropzonePreview.classList.add('d-none');
        if (scanLoading) scanLoading.classList.add('d-none');
        if (scanResultAlert) {
            scanResultAlert.classList.add('d-none');
            scanResultAlert.innerHTML = '';
        }
    };

    if (scanDropzone && scanFileInput) {
        scanDropzone.addEventListener('click', function (e) {
            if (readingLocked) return;
            if (e.target.closest('button')) return;
            scanFileInput.click();
        });

        scanFileInput.addEventListener('change', function () {
            const file = this.files && this.files[0];
            if (!file) return;

            selectedScanFile = file;
            if (scanFileName) scanFileName.textContent = file.name;

            const reader = new FileReader();
            reader.onload = function (e) {
                if (scanPreviewImg) scanPreviewImg.src = e.target.result;
                if (dropzoneEmpty) dropzoneEmpty.classList.add('d-none');
                if (dropzonePreview) dropzonePreview.classList.remove('d-none');
                if (scanResultAlert) scanResultAlert.classList.add('d-none');

                window.startMeterScan();
            };
            reader.readAsDataURL(file);
        });
    }

    window.startMeterScan = function (e) {
        if (e) e.stopPropagation();
        if (readingLocked) return;
        if (!selectedScanFile) {
            alert('Vui lòng chọn ảnh công tơ trước khi quét.');
            return;
        }

        if (scanLoading) scanLoading.classList.remove('d-none');
        if (dropzonePreview) dropzonePreview.classList.add('d-none');
        if (scanResultAlert) scanResultAlert.classList.add('d-none');

        const formData = new FormData();
        formData.append('image', selectedScanFile);
        formData.append('meter_type', currentScanType);
        formData.append('_token', '{{ csrf_token() }}');

        const scanVersion = readingVersion;
        fetch('{{ route("owner.utilities.scan-meter") }}', {
            method: 'POST',
            headers: {
                'Accept': 'application/json'
            },
            body: formData
        })
        .then(async res => {
            const data = await res.json();
            if (!res.ok) {
                throw new Error(data.message || 'Lỗi xử lý hình ảnh');
            }
            return data;
        })
        .then(data => {
            if (readingLocked || scanVersion !== readingVersion) return;
            if (scanLoading) scanLoading.classList.add('d-none');
            if (dropzonePreview) dropzonePreview.classList.remove('d-none');

            if (data.success && data.reading_value !== null && data.reading_value !== undefined) {
                const val = parseFloat(data.reading_value);
                const targetType = data.meter_type || currentScanType;

                let targetInput = null;
                let unit = '';
                if (targetType === 'electricity') {
                    targetInput = inputENew;
                    unit = 'kWh';
                } else {
                    targetInput = inputWNew;
                    unit = 'm³';
                }

                if (targetInput) {
                    targetInput.value = val;
                    targetInput.classList.add('highlight-success');
                    setTimeout(() => targetInput.classList.remove('highlight-success'), 1500);
                }

                calculate();

                if (scanResultAlert) {
                    scanResultAlert.className = 'mt-3 p-2 rounded-2 alert alert-success d-block mb-0';
                    scanResultAlert.innerHTML = `<strong>Đã nhận diện thành công:</strong> ${val} ${unit}<br><span class="small text-muted">Đã tự động điền vào ô Chỉ số mới. Vui lòng kiểm tra lại trước khi lưu.</span>`;
                }
            } else {
                if (scanResultAlert) {
                    scanResultAlert.className = 'mt-3 p-2 rounded-2 alert alert-warning d-block mb-0';
                    scanResultAlert.innerHTML = `${data.message || 'Không thể đọc được số từ ảnh này. Vui lòng thử ảnh nét hơn hoặc nhập tay.'}`;
                }
            }
        })
        .catch(err => {
            console.error('Scan meter error:', err);
            if (scanLoading) scanLoading.classList.add('d-none');
            if (dropzonePreview) dropzonePreview.classList.remove('d-none');
            if (scanResultAlert) {
                scanResultAlert.className = 'mt-3 p-2 rounded-2 alert alert-danger d-block mb-0';
                scanResultAlert.innerHTML = `${err.message || 'Lỗi khi gửi ảnh lên server. Vui lòng kiểm tra lại kết nối.'}`;
            }
        });
    };
});
</script>
@endsection

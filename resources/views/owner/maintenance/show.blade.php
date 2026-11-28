

@extends('Layout.landlord')

@section('title', 'Quản lý sửa chữa | Trọ Ơi')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/tv4/maintenance/show.css') }}">
@endpush

@section('content')


<main class="page-wrap">
  <a href="{{ route('owner.maintenance.index') }}" class="back-link">← Quay lại danh sách sửa chữa</a>
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 my-3">
    <h1 class="h4 fw-bold mb-0" style="color: var(--green-dark);">#TCK-{{ $maintenance->id }} — {{ $maintenance->title }}</h1>
    @php $statusLabels = ['pending' => 'Chờ xử lý', 'processing' => 'Đang sửa', 'completed' => 'Hoàn thành', 'rejected' => 'Đã từ chối']; @endphp
    <span class="badge-status {{ $maintenance->status }}">{{ $statusLabels[$maintenance->status] ?? $maintenance->status }}</span>
  </div>

  @if(session('success'))
    <div class="alert alert-dismissible fade show d-flex align-items-center gap-3 p-3 mb-4 shadow-sm border-0" 
         style="background: #ecfdf5; border-left: 5px solid #10b981 !important; border-radius: 14px; color: #065f46;" role="alert">
      <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0" style="width: 38px; height: 38px; background: #10b981; color: white; font-size: 18px;">
        <i class="bi bi-check-lg"></i>
      </div>
      <div class="flex-grow-1">
        <div class="fw-bold" style="font-size: 14px;">Thành công!</div>
        <div style="font-size: 13px; color: #047857;">{{ session('success') }}</div>
      </div>
      <button type="button" class="btn-close shadow-none" data-bs-dismiss="alert" aria-label="Đóng"></button>
    </div>
  @endif
  @if($errors->any())
    <div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
  @endif

  <div class="panel">
    <h5>Thông tin yêu cầu</h5>
    <div class="row g-3" style="font-size: .9rem;">
      <div class="col-md-6">Phòng: <strong>{{ $maintenance->room->name ?? '' }}</strong></div>
      <div class="col-md-6">Người thuê: <strong>{{ $maintenance->tenant->name ?? '' }}</strong> ({{ $maintenance->tenant->phone ?? '' }})</div>
      <div class="col-md-6">Mức độ: <strong>{{ ['low' => 'Thấp', 'medium' => 'Trung bình', 'high' => 'Cao', 'urgent' => 'Khẩn cấp'][$maintenance->priority] ?? $maintenance->priority }}</strong></div>
      <div class="col-md-6">Gửi lúc: {{ $maintenance->created_at->format('H:i d/m/Y') }}</div>
      @if($maintenance->contract)
      <div class="col-md-6">Hợp đồng: <strong>{{ $maintenance->contract->contract_code }}</strong></div>
      @endif
      @if($maintenance->damage_type)
      <div class="col-md-6">
        Loại hư hại:
        @if($maintenance->damage_type === 'landlord')
          <span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1">Hao mòn tự nhiên (Chủ trọ chịu)</span>
        @else
          <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle px-2 py-1">Do khách làm hỏng (Khách chịu)</span>
        @endif
      </div>
      @endif

      @if($maintenance->cost > 0)
      <div class="col-md-6">Chi phí sửa chữa: <strong class="text-danger">{{ number_format($maintenance->cost) }} đ</strong></div>
      @endif

      @if($maintenance->invoice_id)
      <div class="col-12 mt-2">
        <div class="p-2 px-3 rounded-3 bg-light border d-inline-flex align-items-center gap-2">
          <span><i class="bi bi-receipt"></i> Hóa đơn đính kèm:</span>
          <strong>#{{ $maintenance->invoice?->invoice_code ?? $maintenance->invoice_id }}</strong>
          <a href="{{ route('owner.invoices.show', $maintenance->invoice_id) }}" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size: 12px;">Xem hóa đơn</a>
        </div>
      </div>
      @endif

      @if($maintenance->description)
      <div class="col-12">Mô tả: {{ $maintenance->description }}</div>
      @endif
      @if(!empty($maintenance->images))
      <div class="col-12">
        <span class="text-muted small fw-bold">Ảnh hiện trường ({{ count($maintenance->images) }} ảnh):</span>
        <div class="d-flex flex-wrap gap-2 mt-2">
          @foreach($maintenance->images as $img)
            <a href="{{ asset('storage/' . $img) }}" target="_blank">
              <img src="{{ asset('storage/' . $img) }}" alt="Ảnh hiện trường" style="width: 140px; height: 105px; object-fit: cover; border-radius: 10px; border: 1px solid var(--border);">
            </a>
          @endforeach
        </div>
      </div>
      @endif
      @if($maintenance->owner_note)
      <div class="col-12">
        {{ $maintenance->status === 'rejected' ? 'Lý do từ chối' : 'Ghi chú của bạn' }}:
        {{ $maintenance->owner_note }}
      </div>
      @endif
    </div>
  </div>

  @if(in_array($maintenance->status, ['pending', 'processing', 'completed']))
  <div class="panel">
    <h5>{{ $maintenance->status === 'completed' ? 'Cập nhật phân loại & Hóa đơn chi phí' : 'Cập nhật xử lý' }}</h5>
    <form action="{{ route('owner.maintenance.status', $maintenance->id) }}" method="POST" class="row g-3" id="maintenanceStatusForm">
      @csrf
      @method('PUT')
      @php($selectedStatus = old('status', $maintenance->status))
      <div class="col-md-4">
        <label class="form-label small fw-bold">Trạng thái yêu cầu</label>
        <select name="status" id="statusSelect" class="form-select" required onchange="toggleDamageFlow(this.value); toggleOwnerNoteRequired(this.value)">
          @if($maintenance->status === 'pending')
            <option value="processing" @selected($selectedStatus === 'processing')>Đang sửa</option>
          @elseif($maintenance->status === 'processing')
            <option value="completed" @selected($selectedStatus === 'completed')>Hoàn thành</option>
          @elseif($maintenance->status === 'completed')
            <option value="completed" @selected($selectedStatus === 'completed')>Hoàn thành</option>
            <option value="processing" @selected($selectedStatus === 'processing')>Chuyển lại về Đang sửa</option>
          @endif
          @if(in_array($maintenance->status, ['pending', 'processing']))
            <option value="rejected" @selected($selectedStatus === 'rejected')>Từ chối</option>
          @endif
        </select>
      </div>

      <div class="col-md-8">
        <label for="ownerNoteInput" id="ownerNoteLabel" class="form-label small fw-bold">
          {{ $selectedStatus === 'rejected' ? 'Lý do từ chối' : 'Ghi chú cho người thuê' }}
        </label>
        <textarea name="owner_note" id="ownerNoteInput" rows="2" maxlength="1000" class="form-control"
                  placeholder="{{ $selectedStatus === 'rejected' ? 'Nhập lý do từ chối yêu cầu...' : 'VD: Đã thay linh kiện mới, kiểm tra hoạt động tốt' }}"
                  @required($selectedStatus === 'rejected')>{{ old('owner_note', $maintenance->owner_note) }}</textarea>
        @error('owner_note')
          <div class="text-danger small mt-1">{{ $message }}</div>
        @enderror
      </div>

      {{-- 2 LUỒNG XỬ LÝ HƯ HỎNG: CHỦ TRỌ CHỊU HAY KHÁCH CHỊU --}}
      <div class="col-12" id="damageFlowSection" style="display: {{ old('status', $maintenance->status) === 'completed' ? 'block' : 'none' }};">
        <div class="p-3 rounded-3 border bg-light">
          <label class="form-label small fw-bold text-dark d-block mb-2">Phân loại trách nhiệm chi phí:</label>
          
          <div class="d-flex flex-column gap-2 mb-3">
            <div class="form-check">
              <input class="form-check-input" type="radio" name="damage_type" id="damage_landlord" value="landlord" 
                @checked(old('damage_type', $maintenance->damage_type ?? 'landlord') === 'landlord') onchange="toggleCostInput(false)">
              <label class="form-check-label fw-semibold" for="damage_landlord">
                Hao mòn tự nhiên / Thiết bị cũ (Chủ trọ chịu chi phí)
                <span class="d-block text-muted small fw-normal">Chi phí 0 đ đối với khách thuê, không tạo hóa đơn.</span>
              </label>
            </div>
            <div class="form-check">
              <input class="form-check-input" type="radio" name="damage_type" id="damage_tenant" value="tenant" 
                @checked(old('damage_type', $maintenance->damage_type) === 'tenant') onchange="toggleCostInput(true)">
              <label class="form-check-label fw-semibold" for="damage_tenant">
                Do người thuê làm hỏng (Khách thuê chi trả)
                <span class="d-block text-muted small fw-normal">Hệ thống sẽ tự động tạo hóa đơn riêng kèm mã QR để người thuê thanh toán ngay.</span>
              </label>
            </div>
          </div>

          <div id="costInputWrap" style="display: {{ old('damage_type', $maintenance->damage_type) === 'tenant' ? 'block' : 'none' }}; max-width: 320px;">
            <label class="form-label small fw-bold text-danger">Số tiền sửa chữa (VNĐ):</label>
            <div class="input-group">
              <input type="number" name="cost" id="costInput" min="0" step="1000" 
                value="{{ old('cost', $maintenance->cost > 0 ? (int)$maintenance->cost : '') }}" 
                class="form-control fw-bold" placeholder="VD: 250000">
              <span class="input-group-text fw-bold">đ</span>
            </div>
            @if($maintenance->invoice_id)
              <div class="text-success small mt-1">Đã xuất hóa đơn #{{ $maintenance->invoice?->invoice_code ?? $maintenance->invoice_id }}</div>
            @endif
          </div>
        </div>
      </div>

      <div class="col-12 d-flex gap-2 align-items-center">
        <button type="submit" name="action" value="save" class="btn btn-secondary px-4 fw-semibold" id="btnSave">
          Lưu
        </button>
        <button type="submit" name="action" value="create_invoice" class="btn btn-success px-4 fw-semibold" id="btnCreateInvoice" style="display: {{ (old('status', $maintenance->status) === 'completed' && old('damage_type', $maintenance->damage_type) === 'tenant') ? 'inline-block' : 'none' }};">
          Tạo hóa đơn
        </button>
      </div>
    </form>
  </div>

  <script>
    function toggleDamageFlow(status) {
      const flow = document.getElementById('damageFlowSection');
      const isCompleted = (status === 'completed');
      if (flow) {
        flow.style.display = isCompleted ? 'block' : 'none';
      }
      const tenantRadio = document.getElementById('damage_tenant');
      const isTenant = tenantRadio ? tenantRadio.checked : false;
      toggleCostInput(isCompleted && isTenant);
    }

    function toggleCostInput(show) {
      const costWrap = document.getElementById('costInputWrap');
      const costInput = document.getElementById('costInput');
      const btnCreateInvoice = document.getElementById('btnCreateInvoice');
      if (costWrap) {
        costWrap.style.display = show ? 'block' : 'none';
      }
      if (costInput) {
        if (show) {
          costInput.setAttribute('required', 'required');
        } else {
          costInput.removeAttribute('required');
          costInput.value = '';
        }
      }
      if (btnCreateInvoice) {
        btnCreateInvoice.style.display = show ? 'inline-block' : 'none';
      }
    }

    function toggleOwnerNoteRequired(status) {
      const input = document.getElementById('ownerNoteInput');
      const label = document.getElementById('ownerNoteLabel');
      if (!input) return;

      const isRejecting = status === 'rejected';
      input.required = isRejecting;
      if (label) {
        label.textContent = isRejecting ? 'Lý do từ chối' : 'Ghi chú cho người thuê';
      }
      input.placeholder = isRejecting
        ? 'Nhập lý do từ chối yêu cầu...'
        : 'VD: Đã thay linh kiện mới, kiểm tra hoạt động tốt';
    }

    document.addEventListener('DOMContentLoaded', function() {
      const sel = document.getElementById('statusSelect');
      if (sel) {
        toggleDamageFlow(sel.value);
        toggleOwnerNoteRequired(sel.value);
      }
    });
  </script>
  @endif
</main>


@endsection
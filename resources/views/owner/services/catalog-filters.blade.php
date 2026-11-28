<div class="catalog-toolbar">
    <div class="segmented-filter-wrapper">
        <div class="segmented-filter-bar" role="group" aria-label="Lọc theo trạng thái">
            @foreach (['' => 'Tất cả', 'active' => 'Đang hoạt động', 'inactive' => 'Tạm ngưng'] as $status => $label)
                <button type="button" class="segmented-tab {{ $status === '' ? 'active' : '' }}"
                        data-catalog-status="{{ $status }}" aria-pressed="{{ $status === '' ? 'true' : 'false' }}">
                    <span class="tab-label">{{ $label }}</span>
                    <span class="tab-count">{{ $counts[$status] }}</span>
                </button>
            @endforeach
        </div>
    </div>

    <div class="catalog-search">
        <label for="catalog-search" class="visually-hidden">{{ $searchLabel }}</label>
        <i class="bi bi-search" aria-hidden="true"></i>
        <input type="search" id="catalog-search" class="form-control" data-catalog-search
               placeholder="{{ $searchLabel }}" autocomplete="off">
    </div>
</div>

@push('scripts')
    <script src="{{ asset('js/tv3/services/catalog-filters.js') }}" defer></script>
@endpush

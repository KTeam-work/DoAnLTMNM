@php
    $displayPrice = isset($price)
        ? preg_replace('/,00$/', '', number_format((float) $price, 2, ',', '.'))
        : '';
@endphp
<input type="text" id="service-price" name="price_vnd" class="{{ $inputClass }}"
       value="{{ old('price_vnd', $displayPrice) }}" placeholder="VD: 50.000"
       inputmode="decimal" pattern="([0-9]+|[0-9]{1,3}(\.[0-9]{3})+)(,[0-9]{1,2})?"
       title="Ví dụ: 5.000 hoặc 5.000,50" data-service-price required>

@once
    @push('scripts')
        <script src="{{ asset('js/tv3/services/price.js') }}" defer></script>
    @endpush
@endonce

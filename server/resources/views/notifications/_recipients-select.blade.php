{{-- To/CC/BCC selection of recipients and groups. $prefix = input name prefix, $selected = ['to' => [...], ...] --}}
<div class="row g-2">
    @foreach(['to' => __('To'), 'cc' => __('CC'), 'bcc' => __('BCC')] as $field => $label)
        <div class="col-md-4">
            <label class="form-label small mb-1">{{ $label }}</label>
            <select name="{{ $prefix }}[{{ $field }}][]" class="form-select form-select-sm" multiple size="6">
                @foreach($recipientOptions as $option)
                    <option value="{{ $option['value'] }}" data-customer="{{ $option['customer_id'] }}" @selected(in_array($option['value'], $selected[$field] ?? [], true))>{{ $option['label'] }}</option>
                @endforeach
            </select>
        </div>
    @endforeach
    <div class="col-12 form-text">{{ __('Ctrl/Cmd-click selects several entries. Only global recipients and recipients of the selected customer receive messages; addresses are de-duplicated.') }}</div>
</div>

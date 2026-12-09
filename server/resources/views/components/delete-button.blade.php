@props(['action', 'label' => null, 'confirm' => null])
<form method="POST" action="{{ $action }}" class="d-inline" data-confirm="{{ $confirm ?? __('Really delete?') }}">
    @csrf @method('DELETE')
    <button class="btn btn-sm btn-outline-danger" type="submit"><i class="fa-solid fa-trash"></i> {{ $label ?? __('Delete') }}</button>
</form>

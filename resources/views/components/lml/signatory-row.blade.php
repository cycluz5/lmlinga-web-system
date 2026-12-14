{{--
    One editable signatory row, used by x-lml.signatory-fields (server-rendered
    default row and the <template> the script clones). Not meant for direct use.
--}}
@props(['label' => '', 'name' => '', 'designation' => '', 'align' => 'left', 'sameLine' => false])
@php
    $max = \App\Support\PdfSignatureBlock::MAX_LENGTHS;
@endphp
<div class="lml-signatory-fields__row" role="group" aria-label="Signatory" data-signatory-row>
    <label class="lml-signatory-fields__field">
        <span class="lml-signatory-fields__label">Label</span>
        <input type="text" class="lml-signatory-fields__input lml-focus-ring" data-signatory-field data-signatory-key="label"
            maxlength="{{ $max['label'] }}" value="{{ $label }}" placeholder="Label" autocomplete="off" list="lml-signatory-labels">
    </label>
    <label class="lml-signatory-fields__field">
        <span class="lml-signatory-fields__label">Name</span>
        <input type="text" class="lml-signatory-fields__input lml-focus-ring" data-signatory-field data-signatory-key="name"
            maxlength="{{ $max['name'] }}" value="{{ $name }}" placeholder="Name" autocomplete="off">
    </label>
    <label class="lml-signatory-fields__field">
        <span class="lml-signatory-fields__label">Position</span>
        <input type="text" class="lml-signatory-fields__input lml-focus-ring" data-signatory-field data-signatory-key="designation"
            maxlength="{{ $max['designation'] }}" value="{{ $designation }}" placeholder="Position" autocomplete="off" list="lml-signatory-positions">
    </label>
    <label class="lml-signatory-fields__field">
        <span class="lml-signatory-fields__label">Alignment</span>
        <select class="lml-signatory-fields__input lml-focus-ring" data-signatory-field data-signatory-key="align">
            @foreach (['left' => 'Left', 'center' => 'Center', 'right' => 'Right'] as $value => $title)
                <option value="{{ $value }}" @selected($align === $value)>{{ $title }}</option>
            @endforeach
        </select>
    </label>
    <div class="lml-signatory-fields__actions">
        <label class="lml-signatory-fields__check" data-signatory-same-line-wrap>
            <input type="checkbox" data-signatory-field data-signatory-key="same_line" @checked($sameLine)>
            <span>Same line as previous</span>
        </label>
        <button type="button" class="lml-signatory-fields__remove lml-focus-ring" data-signatory-remove>Remove</button>
    </div>
</div>

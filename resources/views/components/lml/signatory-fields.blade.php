{{--
    Signatory Fields — the user builds the signature block printed at the end of
    exported PDF reports: add Noted by / Approved by / other signatories, pick
    each one's alignment and whether it shares a line with the previous one.
    Not part of any form: the list is remembered in the browser and appended to
    the export URL at click time by resources/js/pages/signatory-fields.js
    (see data-signatory-export triggers).
    Usage: <x-lml.signatory-fields />
--}}
@php
    $presets = \App\Support\PdfSignatureBlock::presets();
    $default = \App\Support\PdfSignatureBlock::resolve()[0];
@endphp

<fieldset {{ $attributes->class(['lml-signatory-fields']) }} data-signatory-fields
    data-signatory-max="{{ \App\Support\PdfSignatureBlock::MAX_SIGNATORIES }}"
    data-signatory-presets="{{ json_encode($presets, JSON_HEX_APOS | JSON_HEX_QUOT) }}">
    <legend class="lml-signatory-fields__legend">Signatories on the printed report</legend>
    <p class="lml-signatory-fields__hint">
        The report prints one signature block per row below. Add Noted by, Approved by or another signatory, choose where each sits
        (left, center or right) and whether it shares a line with the one before. Leave Name or Position empty to leave a blank line
        for handwriting. The Name prints in capital letters. Up to {{ \App\Support\PdfSignatureBlock::MAX_SIGNATORIES }} signatories.
    </p>

    <div data-signatory-list>
        <x-lml.signatory-row
            :label="$default['label']"
            :name="$default['name']"
            :designation="$default['designation']"
            align="left"
            :same-line="false"
        />
    </div>

    <template data-signatory-template>
        <x-lml.signatory-row />
    </template>

    <div class="lml-signatory-fields__add">
        <button type="button" class="lml-signatory-fields__add-btn lml-focus-ring" data-signatory-add="noted_by">+ Noted by</button>
        <button type="button" class="lml-signatory-fields__add-btn lml-focus-ring" data-signatory-add="approved_by">+ Approved by</button>
        <button type="button" class="lml-signatory-fields__add-btn lml-focus-ring" data-signatory-add="other">+ Other</button>
    </div>

    {{-- Suggestions only; any label or position can be typed. --}}
    <datalist id="lml-signatory-labels">
        @foreach (['Prepared by:', 'Noted by:', 'Approved by:'] as $labelOption)
            <option value="{{ $labelOption }}"></option>
        @endforeach
    </datalist>
    <datalist id="lml-signatory-positions">
        @foreach (['Admin', 'BHW', 'BNS', 'BSPO'] as $position)
            <option value="{{ $position }}"></option>
        @endforeach
    </datalist>
</fieldset>

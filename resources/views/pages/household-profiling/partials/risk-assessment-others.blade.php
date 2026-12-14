{{--
    "Please specify" box for the Others checkbox of a Risk Assessment checkbox group.
    Expects: $group (red_flags|past_medical|family_history), $value (typed text), $show (Others ticked), $isView.
--}}
@php
    $othersName = $group.'_others';
    $othersId = 'lml-risk-assess-'.str_replace('_', '-', $group).'-others';
@endphp
<div class="lml-risk-assess__others" data-risk-assess-others-field @unless ($show) hidden @endunless>
    <label for="{{ $othersId }}" class="visually-hidden">Please specify</label>
    <input
        type="text"
        id="{{ $othersId }}"
        name="{{ $othersName }}"
        class="lml-risk-assess__others-input lml-focus-ring"
        placeholder="Please specify"
        maxlength="255"
        value="{{ $value }}"
        @disabled($isView)
        @error($othersName) aria-invalid="true" aria-describedby="err-{{ $othersName }}" @enderror
    >
    @error($othersName)
        <p class="lml-risk-assess__others-error" id="err-{{ $othersName }}">{{ $message }}</p>
    @enderror
</div>

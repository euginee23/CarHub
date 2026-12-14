@props([
    'form',
    'model',
    'legend' => null,
])

{{--
    The fields of a TransferAccountForm: GCash, Maya, or a bank account, and
    whose name it is under. `model` is the form's property name on the page,
    e.g. "refundAccount", so inputs bind as "refundAccount.account_number".
--}}
@php($isBank = $form->method === \App\Enums\TransferMethod::Bank->value)

<div {{ $attributes->class('min-w-0 space-y-4') }} data-test="transfer-account-fields">
    <flux:radio.group wire:model.live="{{ $model }}.method" :label="$legend ?? __('Send the money to')" variant="segmented">
        @foreach (\App\Enums\TransferMethod::cases() as $option)
            <flux:radio :value="$option->value" :label="$option->label()" />
        @endforeach
    </flux:radio.group>

    @if ($isBank)
        <flux:input wire:model="{{ $model }}.bank_name" :label="__('Bank')" :placeholder="__('e.g. BDO, BPI, Landbank')" />
    @endif

    <div class="grid gap-4 sm:grid-cols-2">
        <flux:input
            wire:model="{{ $model }}.account_number"
            :label="$isBank ? __('Account number') : __('Mobile number')"
            :placeholder="$isBank ? '001234567890' : '09171234567'"
            inputmode="numeric"
            data-test="account-number"
        />
        <flux:input wire:model="{{ $model }}.account_name" :label="__('Account name')" :placeholder="__('As registered on the account')" data-test="account-name" />
    </div>
</div>

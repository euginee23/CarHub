{{ __('Hi, :name!', ['name' => $name]) }}

{{ $intro }}

{{ __('Your code: :code', ['code' => $code]) }}

{{ __('This code expires in :minutes minutes. Never share it: CarHub staff and rental companies will never ask you for it.', ['minutes' => $minutes]) }}

{{ config('app.name') }}

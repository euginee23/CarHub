@props([
    'for',
    'guide' => 'card',
    'title',
    'hint' => null,
])

{{--
    Scan an ID or take a selfie with the device camera, like an e-wallet's KYC:
    a live view with a frame to line the ID (or face) up in, then Capture, then
    Use photo. The photo is handed to the hidden file input named by `for` and a
    change event is fired, so it goes through the same checks and Livewire upload
    as a chosen file. Without a camera (or permission), the renter is told and can
    choose a photo instead with the picker below it.
--}}
@php($facing = $guide === 'face' ? 'user' : 'environment')

<div
    x-data="{
        open: false,
        starting: false,
        captured: false,
        failed: '',
        stream: null,
        async start() {
            this.failed = '';
            if (! navigator.mediaDevices?.getUserMedia) {
                this.failed = @js(__('This browser cannot open the camera. Choose a photo instead.'));
                return;
            }
            this.starting = true;
            try {
                this.stream = await navigator.mediaDevices.getUserMedia({
                    video: { facingMode: @js($facing), width: { ideal: 1920 }, height: { ideal: 1080 } },
                    audio: false,
                });
                this.open = true;
                this.captured = false;
                await this.$nextTick();
                this.$refs.video.srcObject = this.stream;
                await this.$refs.video.play();
            } catch (error) {
                this.stop();
                this.failed = @js(__('We could not open your camera. Allow camera access in your browser, or choose a photo instead.'));
            } finally {
                this.starting = false;
            }
        },
        capture() {
            const video = this.$refs.video;
            const canvas = this.$refs.canvas;
            canvas.width = video.videoWidth;
            canvas.height = video.videoHeight;
            canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
            this.captured = true;
            video.pause();
        },
        retake() {
            this.captured = false;
            this.$refs.video.play();
        },
        use() {
            this.$refs.canvas.toBlob((blob) => {
                const file = new File([blob], @js($guide === 'face' ? 'selfie' : 'id-scan') + '-' + Date.now() + '.jpg', { type: 'image/jpeg' });
                const transfer = new DataTransfer();
                transfer.items.add(file);
                const input = document.getElementById(@js($for));
                input.files = transfer.files;
                input.dispatchEvent(new Event('change', { bubbles: true }));
                this.stop();
            }, 'image/jpeg', 0.9);
        },
        stop() {
            this.stream?.getTracks().forEach((track) => track.stop());
            this.stream = null;
            this.open = false;
            this.captured = false;
        },
    }"
    x-on:keydown.escape.window="if (open) stop()"
    {{ $attributes->class('min-w-0') }}
>
    <button
        type="button"
        x-on:click="start()"
        x-bind:disabled="starting"
        class="flex w-full min-w-0 flex-col items-center gap-2 rounded-xl border-2 border-brand-500 bg-brand-50/60 px-4 py-6 text-center transition-colors hover:bg-brand-50 disabled:opacity-60"
        data-test="camera-open"
    >
        <span class="flex size-11 items-center justify-center rounded-full bg-brand-600 text-white">
            <flux:icon :name="$guide === 'face' ? 'face-smile' : 'camera'" />
        </span>
        <span class="text-sm font-semibold text-zinc-900">
            <span x-show="! starting">{{ $title }}</span>
            <span x-show="starting" x-cloak>{{ __('Opening camera…') }}</span>
        </span>
        @if ($hint)
            <span class="max-w-sm text-xs text-zinc-600">{{ $hint }}</span>
        @endif
    </button>

    <p x-show="failed" x-cloak role="alert" class="mt-2 text-sm font-medium text-red-600" x-text="failed"></p>

    <div x-show="open" x-cloak class="fixed inset-0 z-[100] flex flex-col bg-black" role="dialog" aria-modal="true" aria-label="{{ $title }}">
        <div class="relative flex-1 overflow-hidden">
            <video x-ref="video" playsinline muted class="absolute inset-0 size-full object-cover {{ $guide === 'face' ? '-scale-x-100' : '' }}"></video>
            <canvas x-ref="canvas" x-show="captured" class="absolute inset-0 size-full object-contain bg-black"></canvas>

            {{-- The frame to line things up in. The dark surround is a huge box-shadow around the cut-out. --}}
            <div x-show="! captured" class="pointer-events-none absolute inset-0 flex items-center justify-center p-6">
                @if ($guide === 'face')
                    <div class="flex flex-col items-center gap-4">
                        <div class="aspect-[3/4] w-56 rounded-[50%] border-4 border-white/90 shadow-[0_0_0_9999px_rgba(0,0,0,0.55)] sm:w-64"></div>
                        <div class="aspect-[1.586] w-32 rounded-lg border-2 border-dashed border-white/80"></div>
                    </div>
                @else
                    <div class="aspect-[1.586] w-full max-w-md rounded-2xl border-4 border-white/90 shadow-[0_0_0_9999px_rgba(0,0,0,0.55)]"></div>
                @endif
            </div>

            <p class="absolute inset-x-0 top-0 bg-gradient-to-b from-black/70 to-transparent px-6 pb-10 pt-6 text-center text-sm font-medium text-white">
                <span x-show="! captured">
                    {{ $guide === 'face'
                        ? __('Fit your face in the oval and hold one of your IDs below your chin, with its photo facing the camera.')
                        : __('Place the front of your ID inside the frame. Make sure it is sharp, well lit, and without glare.') }}
                </span>
                <span x-show="captured" x-cloak>{{ __('Is everything readable? Retake it if not.') }}</span>
            </p>
        </div>

        <div class="flex items-center justify-center gap-3 bg-black px-6 py-6">
            <button type="button" x-on:click="stop()" class="rounded-full px-5 py-3 text-sm font-semibold text-white/80 hover:text-white">{{ __('Cancel') }}</button>

            <button
                type="button"
                x-show="! captured"
                x-on:click="capture()"
                class="flex size-16 items-center justify-center rounded-full border-4 border-white bg-white/20 hover:bg-white/30"
                aria-label="{{ __('Capture') }}"
                data-test="camera-capture"
            ></button>

            <button type="button" x-show="captured" x-cloak x-on:click="retake()" class="rounded-full border border-white/40 px-5 py-3 text-sm font-semibold text-white hover:bg-white/10">{{ __('Retake') }}</button>
            <button type="button" x-show="captured" x-cloak x-on:click="use()" class="rounded-full bg-brand-600 px-5 py-3 text-sm font-semibold text-white hover:bg-brand-700" data-test="camera-use">{{ __('Use photo') }}</button>
        </div>
    </div>
</div>

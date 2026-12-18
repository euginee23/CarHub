---
paths:
  - 'resources/views/**'
---

# Views

## $wire.$upload is callback-based in the installed Livewire (4.4)
The current Livewire docs show `await $wire.$upload('prop', file)` returning a promise, but livewire/livewire v4.4.0 only takes callbacks: $upload(name, file, onFinish, onError, onProgress, onCancel), and awaiting it resolves immediately with nothing uploaded. Wrap it in a Promise, as the checkout signing form does, then call the action. Livewire::test()->set() skips this JS path, so check uploads in a browser.

## x-ref on an element with its own x-data is invisible to the parent
Alpine registers an x-ref on the closest x-data root, and an element with its own x-data is its own root. So `<div x-ref="pad" x-data="signaturePad">` puts "pad" on the pad's component, and the parent's `this.$refs.pad` is undefined. To reach a nested component from its parent, give it a data attribute and use `Alpine.$data(this.$root.querySelector('[data-signature-pad]'))`, as the checkout signing form does. Always test the real button in a browser: calling the child's methods from the console skips this path.

## $wire.$interceptMessage's remover throws in Livewire 4.4
In livewire/livewire 4.4.0, calling the function returned by `$wire.$interceptMessage(...)` throws "messageInterceptorCallbacksByComponent.delete is not a function" (the store is a WeakBag). Register the interceptor once in Alpine's init() and return early inside it when it shouldn't act (e.g. `if (! this.saving) return;`), never in a try/finally that removes it. Also, a 419 or network failure on `$upload`'s first request (_startUpload) never calls its error callback, so use onError/onFailure to give up the wait, and call preventDefault() on a 419 to replace Livewire's "This page has expired" confirm with your own message.

## "The file failed to upload." means the temp upload request died
Livewire shows "The {name} failed to upload." when its /livewire-{hash}/upload-file request fails before validation runs. On production that was nginx's default 1 MB body limit (413). The CarHub nginx site now sets client_max_body_size 20M, and PHP-FPM allows 10 MB (99-uploads.ini). Check the nginx error log for "too large body" before debugging the component. The ID form (identity.id-documents) stops files over VerificationDocument::MAX_UPLOAD_KILOBYTES in an x-on:change.capture guard before Livewire sees them, and overrides _uploadErrored with a plain-language message.

## Never name a Livewire action after a $wire alias (upload, set, call…)
Livewire 4.4's $wire proxy checks an alias table before component methods, so wire:submit="upload" calls the JS $wire.upload() file uploader, not your PHP upload(). It threw "Cannot read properties of undefined (reading 'name')" and left the ID form's button spinning forever. The reserved names include on, el, id, js, get, set, refs, call, hook, watch, dirty, effect, commit, errors, island, upload, entangle, dispatch, intercept, removeUpload, cancelUpload and uploadMultiple. Livewire::test()->call() goes straight to PHP and never catches this. tests/Unit/LivewireActionNamesTest.php reads the table from the installed livewire.js and fails on a clash.

## Block submit while a wire:model file upload is still running
wire:model file inputs start uploading as soon as files are picked, and nothing stops the form's submit from racing them. On Nov 30 a company picked photos last and pressed Save at once on a phone, and 4 of 5 vehicles were saved without photos. Track livewire-upload-start/finish/error/cancel in Alpine and x-bind:disabled the submit button; a disabled default button also blocks Enter-key submits. The vehicle form does this with photosUploading; the ID form hides its button while uploading. Multiple uploads append to the array in 4.4 (_finishUpload $append = true).

## Flux fields are grids: give long-content children min-w-0
flux:field renders ui-field with display:grid, so its children default to min-width:auto. A child holding a nowrap/truncate filename grows to the full name and widens the whole page on phones. This is also why Flux's own file input overflowed on mobile: its name div is truncate without min-w-0. Put min-w-0 on custom cards inside a flux:field. When checking overflow in mobile emulation, compare scrollWidth to the device width, not innerWidth: mobile Chrome widens the layout viewport to fit wide content.

## Livewire keeps old validation errors until that field is validated again
Errors persist across requests. After pressing Upload ID with nothing attached, "The ID photo field is required." stayed in the bag after a photo was uploaded, and any @if (! $errors->has('file')) UI stayed hidden. For file inputs, re-check in updated{Prop}() with validateOnly(), which clears that field's old error and keeps the others, as identity.id-documents does in updatedFile().

## Never give a Livewire property and action the same name
$wire answers a name with the component's property before its methods, so wire:submit="refund" on a component that also has public $refund reads the property and never calls refund(): the button spins forever and nothing reaches the server. Feature tests that ->call() the action miss it. If a query-string name must match an action, rename the property and keep the URL with #[Url(as: '...')]. tests/Unit/LivewireActionNamesTest.php guards this.

## Flux tables never wrap: long text in a cell needs whitespace-normal
flux:table puts whitespace-nowrap on the whole table, so a max-w-* on a note inside a cell does nothing, and a long refund reason widened the admin Payments table past the screen (Dec 18, 2026). Give every free-text line in a cell (reasons, notes, accounts, references) `max-w-56 whitespace-normal [overflow-wrap:anywhere]`, as admin payments, payouts, users and vehicles do.

## Text people type can be one huge word: wrap it in flex rows
On Dec 18, 2026 a company typed a 90-letter description with no spaces and it widened the vehicle page on phones. app.css now sets body overflow-wrap:break-word, makes template-less grid columns minmax(0,auto), and gives Flux callout text min-width:0. Those cover block text and single-column grids. Typed text (names, locations, notes, references) that sits in a flex row next to an icon or badge still needs `min-w-0 [overflow-wrap:anywhere]` on that text. Two-column page layouts use `lg:grid-cols-[minmax(0,1fr)_20rem]`, never plain 1fr. Don't put overflow-wrap:anywhere on body: short badges such as "Verified" then shrink and break mid-word. Check with very long words at 360 and 390px, measuring left+scrollWidth, not just box widths.

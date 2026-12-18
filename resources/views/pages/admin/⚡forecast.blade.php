<?php

use App\Actions\Forecasting\StartDemandForecast;
use App\Enums\VehicleType;
use App\Livewire\Forms\ForecastDatasetForm;
use App\Models\DemandForecast;
use App\Services\Forecasting\DemandDataset;
use App\Services\Forecasting\ForecastOverview;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('Demand forecast')] class extends Component {
    use WithFileUploads;

    /**
     * The body type the charts show, or empty for all of them.
     */
    #[Url(as: 'type')]
    public string $bodyType = '';

    public ForecastDatasetForm $form;

    /**
     * Whether this page started the run that is training, so it can say when it is done.
     */
    public bool $watching = false;

    /**
     * Everything shown about the stored forecast.
     */
    #[Computed]
    public function overview(): ForecastOverview
    {
        return new ForecastOverview;
    }

    /**
     * The latest forecast from today on.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function latest(): ?array
    {
        return $this->overview->latest();
    }

    /**
     * The run that is waiting or training, if any.
     *
     * @return array{started_at: string, source: string|null}|null
     */
    #[Computed]
    public function running(): ?array
    {
        return StartDemandForecast::running();
    }

    /**
     * The body type picked for the charts.
     */
    #[Computed]
    public function chosenType(): ?VehicleType
    {
        return VehicleType::tryFrom($this->bodyType);
    }

    /**
     * Retrain the LSTM on CarHub's own booking history.
     */
    public function retrain(StartDemandForecast $startDemandForecast): void
    {
        $startDemandForecast->handle(Auth::user());

        $this->afterStarting(__('Training the LSTM on CarHub\'s booking history…'));
    }

    /**
     * Retrain the LSTM on an uploaded public dataset.
     */
    public function trainOnDataset(StartDemandForecast $startDemandForecast): void
    {
        $this->form->validate();

        $summary = $startDemandForecast->handle(
            Auth::user(),
            $this->form->file,
            trim($this->form->date_column),
            trim($this->form->type_column) ?: null,
            trim($this->form->count_column) ?: null,
        );

        $this->form->reset();
        Flux::modal('forecast-dataset')->close();

        $this->afterStarting(__('Read :rows bookings from :first to :last. Training the LSTM…', [
            'rows' => number_format($summary['rows'] ?? 0),
            'first' => $summary['first_day'] ?? '?',
            'last' => $summary['last_day'] ?? '?',
        ]));
    }

    /**
     * Check a picked dataset straight away, clearing an earlier error for it, and
     * read its columns so they can be picked from a list with a guess filled in.
     */
    public function updatedFormFile(): void
    {
        $this->form->columns = [];
        $this->form->sample = [];

        $this->form->validateOnly('file');

        $inspection = app(DemandDataset::class)->inspect((string) $this->form->file?->getRealPath());

        if ($inspection['columns'] === []) {
            $this->addError('form.file', __('This file has no header row of column names.'));

            return;
        }

        $this->form->columns = $inspection['columns'];
        $this->form->sample = $inspection['sample'];
        $this->form->date_column = $inspection['date'] ?? $inspection['columns'][0];
        $this->form->type_column = $inspection['type'] ?? '';
        $this->form->count_column = $inspection['count'] ?? '';
        $this->resetValidation(['form.date_column', 'form.type_column', 'form.count_column']);
    }

    /**
     * Called every few seconds while a run is training: show the new forecast once it is done.
     */
    public function checkProgress(): void
    {
        unset($this->running);

        if ($this->running !== null) {
            return;
        }

        unset($this->overview, $this->latest);

        if ($this->watching) {
            $this->watching = false;
            Flux::toast(variant: 'success', text: __('The forecast is up to date.'));
        }
    }

    /**
     * Follow a run that was just started; on the sync queue it has already finished.
     */
    protected function afterStarting(string $message): void
    {
        unset($this->running);
        $this->watching = true;

        if ($this->running === null) {
            $this->checkProgress();

            return;
        }

        Flux::toast(text: $message);
    }
}; ?>

@php
    $latest = $this->latest;
    $running = $this->running;
    $chosen = $this->chosenType;
    $overview = $this->overview;
    $lastError = $overview->lastError();
    $config = config('carhub.forecasting');
    $backendLabels = ['torch' => 'PyTorch', 'tensorflow' => 'TensorFlow', 'jax' => 'JAX'];
@endphp

<div>
    <x-app.page-header :title="__('Demand forecast')" :description="__('An LSTM neural network learns from past booking requests and predicts how many each body type will get over the next :days days.', ['days' => $config['horizon']])" />

    <x-app.content class="space-y-8">
        <div class="flex flex-wrap items-center gap-3">
            <flux:button variant="primary" icon="arrow-path" wire:click="retrain" :disabled="$running !== null" data-test="retrain">{{ __('Retrain now') }}</flux:button>
            <flux:modal.trigger name="forecast-dataset">
                <flux:button icon="arrow-up-tray" :disabled="$running !== null" data-test="open-dataset">{{ __('Train on a public dataset') }}</flux:button>
            </flux:modal.trigger>
            <p class="text-sm text-zinc-500">{{ __('It also retrains by itself every Sunday at 2:00 AM on CarHub\'s booking history.') }}</p>
        </div>
        <flux:error name="forecast" />

        @if ($running)
            <div wire:poll.3s="checkProgress" data-test="forecast-running">
                <flux:callout icon="arrow-path" color="blue">
                    <flux:callout.heading>{{ __('Training the LSTM…') }}</flux:callout.heading>
                    <flux:callout.text>
                        {{ __('Started :ago on :source. It takes a minute or two; this page updates by itself.', [
                            'ago' => CarbonImmutable::parse($running['started_at'])->diffForHumans(),
                            'source' => $running['source'] ?? __('CarHub\'s booking history'),
                        ]) }}
                    </flux:callout.text>
                </flux:callout>
            </div>
        @endif

        @if (! $overview->engineInstalled())
            <flux:callout variant="warning" icon="exclamation-triangle" data-test="engine-missing">
                <flux:callout.heading>{{ __('The LSTM is not installed on this server') }}</flux:callout.heading>
                <flux:callout.text>{{ __('Every body type uses the seasonal fallback until its Python environment is installed (see ml/requirements.txt).') }}</flux:callout.text>
            </flux:callout>
        @elseif ($lastError)
            <flux:callout variant="warning" icon="exclamation-triangle" data-test="last-error">
                <flux:callout.heading>{{ __('The last run could not use the LSTM') }}</flux:callout.heading>
                <flux:callout.text class="[overflow-wrap:anywhere]">{{ $lastError }}</flux:callout.text>
            </flux:callout>
        @endif

        @if ($latest === null)
            <x-dashboard.panel :title="__('No forecast yet')">
                <p class="text-sm text-zinc-600">{{ __('Press Retrain now to train the LSTM on CarHub\'s booking history and forecast the coming weeks.') }}</p>
            </x-dashboard.panel>
        @else
            @php
                $total30 = collect($latest['types'])->sum('next30');
                $recentTotal = array_sum($overview->recentByType());
                $days = count($latest['daily']);
                $fromCarHub = $latest['source'] === 'carhub';
            @endphp

            <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
                <x-dashboard.stat
                    :label="__('Last trained')"
                    :value="$latest['trainedAt']->diffForHumans(short: true)"
                    :hint="$latest['trainedAt']->format('M j, Y g:i A').' · '.($latest['source'] === 'carhub' ? __('CarHub\'s booking history') : $latest['source'])"
                    data-test="last-trained"
                />
                <x-dashboard.stat
                    :label="__('Forecast by the LSTM')"
                    :value="__(':lstm of :total', ['lstm' => $latest['lstmTypes'], 'total' => count($latest['types'])])"
                    :hint="__('Body types; the rest use the seasonal fallback')"
                    data-test="lstm-count"
                />
                <x-dashboard.stat
                    :label="__('Requests expected')"
                    :value="\App\Support\ChartScale::compact(round($total30, 1))"
                    :hint="$fromCarHub ? __('Next :days days, all body types', ['days' => $days]) : __('Next :days days, at the dataset\'s scale', ['days' => $days])"
                />
                <x-dashboard.stat
                    :label="__('Recent demand')"
                    :value="\App\Support\ChartScale::compact(round($recentTotal, 2))"
                    :hint="__('Requests a day, last :weeks weeks', ['weeks' => ForecastOverview::RECENT_DAYS / 7])"
                />
            </div>

            <div class="space-y-4">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <flux:heading size="lg">{{ $chosen ? __(':type demand', ['type' => $chosen->label()]) : __('Demand, all body types') }}</flux:heading>
                    <flux:select wire:model.live="bodyType" size="sm" class="max-w-48" data-test="body-type">
                        <flux:select.option value="">{{ __('All body types') }}</flux:select.option>
                        @foreach (VehicleType::cases() as $type)
                            <flux:select.option :value="$type->value">{{ $type->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                <div class="grid gap-6 lg:grid-cols-2">
                    <x-dashboard.panel
                        :title="__('Booking requests, last :weeks weeks', ['weeks' => ForecastOverview::RECENT_DAYS / 7])"
                        :description="$fromCarHub ? __('CarHub\'s requests by pickup day: what the model learned from') : __('CarHub\'s requests by pickup day (this forecast learned from :source)', ['source' => $latest['source']])"
                    >
                        <x-chart.columns :data="$overview->recentDaily($chosen)" :value-label="__('Requests')" />
                    </x-dashboard.panel>
                    <x-dashboard.panel :title="__('Forecast, next :days days', ['days' => $days])" :description="__('Predicted booking requests per day')">
                        <x-chart.columns :data="$chosen ? ($latest['types'][$chosen->value]['daily'] ?? []) : $latest['daily']" :decimals="2" :value-label="__('Predicted requests')" data-test="forecast-chart" />
                    </x-dashboard.panel>
                </div>
            </div>

            <div class="space-y-4">
                <flux:heading size="lg">{{ __('By body type') }}</flux:heading>
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($latest['types'] as $row)
                        @php($isLstm = $row['method'] === DemandForecast::METHOD_LSTM)
                        <div wire:key="type-{{ $row['type']->value }}" class="min-w-0 rounded-2xl border border-zinc-200 bg-white p-5" data-test="type-card">
                            <div class="flex items-start justify-between gap-3">
                                <p class="font-semibold text-zinc-900">{{ $row['type']->label() }}</p>
                                @if ($isLstm)
                                    <flux:badge color="green" size="sm" icon="cpu-chip">{{ __('LSTM') }}</flux:badge>
                                @else
                                    <flux:badge color="zinc" size="sm">{{ __('Seasonal fallback') }}</flux:badge>
                                @endif
                            </div>

                            <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
                                <div>
                                    <dt class="text-xs text-zinc-500">{{ __('Next 7 days') }}</dt>
                                    <dd class="font-semibold text-zinc-900 tabular-nums">{{ number_format($row['next7'], 1) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-xs text-zinc-500">{{ __('Next :days days', ['days' => count($row['daily'])]) }}</dt>
                                    <dd class="font-semibold text-zinc-900 tabular-nums">{{ number_format($row['next30'], 1) }}</dd>
                                </div>
                                <div class="col-span-2">
                                    <dt class="text-xs text-zinc-500">{{ $fromCarHub ? __('Per day, forecast vs. last :weeks weeks', ['weeks' => ForecastOverview::RECENT_DAYS / 7]) : __('Per day, forecast') }}</dt>
                                    <dd class="text-zinc-900 tabular-nums">
                                        {{ number_format($row['perDay'], 2) }}
                                        @if ($fromCarHub)
                                            {{ __('vs.') }} {{ number_format($row['recentPerDay'], 2) }}
                                        @endif
                                        @if ($fromCarHub && $row['change'] !== null)
                                            <span @class(['ms-1 text-xs font-medium', 'text-green-700' => $row['change'] >= 0, 'text-amber-700' => $row['change'] < 0])>
                                                ({{ ($row['change'] >= 0 ? '+' : '').round($row['change'] * 100) }}%)
                                            </span>
                                        @endif
                                    </dd>
                                </div>
                            </dl>

                            <p class="mt-4 border-t border-zinc-100 pt-3 text-xs text-zinc-500 [overflow-wrap:anywhere]">
                                @if ($isLstm)
                                    {{ __('Validation error (MAE): :mae requests a day · :windows training windows', [
                                        'mae' => number_format((float) ($row['meta']['val_mae'] ?? 0), 2),
                                        'windows' => number_format((int) ($row['meta']['train_windows'] ?? 0)),
                                    ]) }}
                                @else
                                    {{ __('Average for each weekday over the last 8 weeks. Why not the LSTM: :reason', ['reason' => rtrim((string) ($row['meta']['reason'] ?? __('unknown')), '.')]) }}
                                @endif
                            </p>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        <div class="grid gap-6 lg:grid-cols-2">
            <x-dashboard.panel :title="__('How the model works')">
                <dl class="space-y-3 text-sm" data-test="model-details">
                    <div>
                        <dt class="font-medium text-zinc-900">{{ __('What it learns from') }}</dt>
                        <dd class="text-zinc-600">{{ __('Booking requests per day and body type: CarHub\'s own over the last :days days (cancelled requests count: someone wanted the car), or a public rental dataset uploaded here (its latest :max days, split across body types like CarHub\'s fleet when it has no car class).', ['days' => $config['history_days'], 'max' => \App\Services\Forecasting\DemandDataset::MAX_DAYS]) }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-zinc-900">{{ __('Input') }}</dt>
                        <dd class="text-zinc-600">{{ __('The last :lookback days, each as the request count scaled to 0–1 plus the day of the week, so it learns weekend peaks.', ['lookback' => $config['lookback']]) }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-zinc-900">{{ __('Network') }}</dt>
                        <dd class="text-zinc-600">{{ __('One per body type: LSTM (32 units) → Dropout 10% → Dense 16 (ReLU) → Dense 1. Adam optimizer, mean squared error, up to 60 epochs with early stopping.') }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-zinc-900">{{ __('Accuracy check') }}</dt>
                        <dd class="text-zinc-600">{{ __('The last 20% of the history is held out of training; the mean absolute error (MAE) on it is shown on each body type.') }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-zinc-900">{{ __('Forecast') }}</dt>
                        <dd class="text-zinc-600">{{ __('One day at a time for :horizon days, each prediction fed back in as history for the next.', ['horizon' => $config['horizon']]) }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-zinc-900">{{ __('Seasonal fallback') }}</dt>
                        <dd class="text-zinc-600">{{ __('A body type with under :min days of history or fewer than 10 requests uses the average for each weekday over the last 8 weeks instead.', ['min' => $config['min_history_days']]) }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-zinc-900">{{ __('Engine') }}</dt>
                        <dd class="text-zinc-600">
                            @if ($latest && $latest['backend'])
                                {{ __('Python with Keras 3, running on :backend.', ['backend' => $backendLabels[$latest['backend']] ?? $latest['backend']]) }}
                            @else
                                {{ __('Python with Keras 3 (TensorFlow or PyTorch).') }}
                            @endif
                        </dd>
                    </div>
                </dl>
            </x-dashboard.panel>

            <x-dashboard.panel :title="__('Recent runs')">
                @forelse ($overview->runs() as $run)
                    <div wire:key="run-{{ $run->id }}" class="py-2 text-sm first:pt-0" data-test="forecast-run">
                        <p class="text-zinc-900 [overflow-wrap:anywhere]">{{ $run->description }}</p>
                        <p class="text-xs text-zinc-500">
                            {{ $run->created_at->format('M j, Y g:i A') }} ·
                            {{ $run->actor ? __('by :name', ['name' => $run->actor->name]) : __('by the system (weekly schedule or server command)') }}
                        </p>
                    </div>
                @empty
                    <p class="text-sm text-zinc-500">{{ __('No runs yet.') }}</p>
                @endforelse
            </x-dashboard.panel>
        </div>
    </x-app.content>

    <flux:modal name="forecast-dataset" class="w-full md:w-lg">
        <form
            wire:submit="trainOnDataset"
            class="space-y-5"
            x-data="{ datasetUploading: false }"
            x-on:livewire-upload-start="datasetUploading = true"
            x-on:livewire-upload-finish="datasetUploading = false"
            x-on:livewire-upload-error="datasetUploading = false"
            x-on:livewire-upload-cancel="datasetUploading = false"
        >
            <div>
                <flux:heading size="lg">{{ __('Train on a public dataset') }}</flux:heading>
                <flux:text class="mt-2">{{ __('While CarHub\'s own history is short, the LSTM can learn from a public car rental dataset (for example from Kaggle): a CSV with one row per booking, or one row per day or hour with how many bookings it had. Its dates are moved forward by whole weeks so the forecast starts today.') }}</flux:text>
            </div>

            <flux:field>
                <input id="forecast-dataset-file" type="file" wire:model="form.file" accept=".csv,text/csv" class="peer sr-only" data-test="dataset-file" />
                <x-upload.picker
                    for="forecast-dataset-file"
                    icon="table-cells"
                    :title="$form->file ? $form->file->getClientOriginalName() : __('Choose a CSV file')"
                    :hint="__('CSV up to :size MB.', ['size' => ForecastDatasetForm::MAX_KILOBYTES / 1024])"
                    class="[overflow-wrap:anywhere]"
                    x-show="! datasetUploading"
                />
                <div x-show="datasetUploading" x-cloak class="flex items-center gap-2 text-sm text-zinc-600"><flux:icon.loading class="size-4" /> {{ __('Uploading…') }}</div>
                <flux:error name="form.file" />
                <flux:error name="dataset" />
            </flux:field>

            @if ($form->columns === [])
                <flux:text class="text-sm" data-test="columns-pending">{{ __('Choose the file first. CarHub reads its column names, so you pick each one from a list.') }}</flux:text>
            @else
                <div class="space-y-5" data-test="dataset-columns">
                    @if ($form->sample !== [])
                        <div class="rounded-lg bg-zinc-50 px-3 py-2 text-xs text-zinc-600 [overflow-wrap:anywhere]" data-test="dataset-sample">
                            <span class="font-medium text-zinc-900">{{ __('First row of the file:') }}</span>
                            {{ collect($form->sample)->map(fn ($value, $column) => $column.' = '.($value === '' ? '—' : $value))->implode(' · ') }}
                        </div>
                    @endif

                    <flux:select wire:model="form.date_column" :label="__('Date column')" :description="__('Which column holds the day of each row (its name, not a date).')" data-test="date-column">
                        @foreach ($form->columns as $column)
                            <flux:select.option :value="$column">{{ $column }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model="form.count_column" :label="__('Count column')" :description="__('Which column holds how many bookings each row stands for, e.g. demand. Choose none only when each row is one booking.')" data-test="count-column">
                        <flux:select.option value="">{{ __('None: each row is one booking') }}</flux:select.option>
                        @foreach ($form->columns as $column)
                            <flux:select.option :value="$column">{{ $column }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model="form.type_column" :label="__('Car class column')" :badge="__('Optional')" :description="__('Car class or body type, e.g. SUV or Economy. With none, each day is split across body types like CarHub\'s fleet.')" data-test="type-column">
                        <flux:select.option value="">{{ __('None: split like CarHub\'s fleet') }}</flux:select.option>
                        @foreach ($form->columns as $column)
                            <flux:select.option :value="$column">{{ $column }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
            @endif

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" x-bind:disabled="datasetUploading" data-test="train-dataset">{{ __('Upload and train') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>

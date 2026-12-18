<?php

namespace App\Livewire\Forms;

use Illuminate\Contracts\Validation\ValidationRule;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Form;

/**
 * A public car rental dataset (for example from Kaggle) for the LSTM to learn
 * from while CarHub's own booking history is short, and which of its columns
 * hold the date, the car class, and a count.
 */
class ForecastDatasetForm extends Form
{
    /**
     * The most a dataset may weigh, in kilobytes (PHP on the server takes 10 MB uploads).
     */
    public const int MAX_KILOBYTES = 10240;

    public ?TemporaryUploadedFile $file = null;

    public string $date_column = 'date';

    public string $type_column = '';

    public string $count_column = '';

    /**
     * The validation rules for the form.
     *
     * @return array<string, array<int, ValidationRule|string>>
     */
    protected function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:'.self::MAX_KILOBYTES],
            'date_column' => ['required', 'string', 'max:100'],
            'type_column' => ['nullable', 'string', 'max:100'],
            'count_column' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * Friendlier names for the fields in error messages.
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'file' => __('dataset'),
            'date_column' => __('date column'),
            'type_column' => __('car class column'),
            'count_column' => __('count column'),
        ];
    }
}

<?php

namespace App\Livewire\Forms;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Form;

/**
 * A public car rental dataset (for example from Kaggle) for the LSTM to learn
 * from while CarHub's own booking history is short, and which of its columns
 * hold the date, the car class, and a count. The columns are picked from the
 * file's own header once it is uploaded.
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
     * The uploaded file's column names, read from its header.
     *
     * @var list<string>
     */
    public array $columns = [];

    /**
     * The uploaded file's first row, by column, to show what each column holds.
     *
     * @var array<string, string>
     */
    public array $sample = [];

    /**
     * The validation rules for the form.
     *
     * @return array<string, array<int, ValidationRule|string>>
     */
    protected function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:'.self::MAX_KILOBYTES],
            'date_column' => ['required', 'string', 'max:100', ...$this->oneOfTheColumns()],
            'type_column' => ['nullable', 'string', 'max:100', ...$this->oneOfTheColumns()],
            'count_column' => ['nullable', 'string', 'max:100', ...$this->oneOfTheColumns()],
        ];
    }

    /**
     * Once the header is read, a column must be one of the file's own.
     *
     * @return array<int, In>
     */
    protected function oneOfTheColumns(): array
    {
        return $this->columns === [] ? [] : [Rule::in($this->columns)];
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

<?php

namespace App\Tools;

use App\Models\Category;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator as LaravelValidator;

/**
 * Arguments come from the LLM: untrusted. Every tool validates them here and answers
 * a bad call with a structured error (never an exception), so the model can retry.
 * Only declared parameters pass; values reach the queries as bindings, never as SQL.
 */
trait ValidatesArguments
{
    /** Inclusive day count of the longest period a tool accepts. */
    private const MAX_PERIOD_DAYS = 366;

    private const DIRECTIONS = ['in', 'out'];

    /**
     * @param  array<string, list<mixed>>  $rules  one entry per declared parameter
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null} [arguments, error]
     */
    private function validateArguments(array $args, array $rules): array
    {
        // The LLM often sends null for an optional parameter it does not use.
        $args = array_filter($args, fn ($value) => $value !== null);
        $properties = $this->parameters()['properties'];

        $unknown = array_diff(array_keys($args), array_keys($properties));
        if ($unknown !== []) {
            return [$args, [
                'error' => 'Unknown parameter(s): '.Str::limit(implode(', ', $unknown), 50).'.',
                'valid_options' => array_keys($properties),
            ]];
        }

        // Stop at the first failure, so later rules only see a string or number that is not blank
        // ("filled": a present but blank value is an error, not a missing filter).
        $rules = array_map(fn (array $fieldRules) => ['bail', $this->scalarRule(), 'filled', ...$fieldRules], $rules);
        $validator = Validator::make($args, $rules)->after(fn ($validator) => $this->validatePeriod($validator));

        // The model reads these errors next to English tool descriptions: keep them English
        // whatever language the panel is in.
        $locale = App::getLocale();
        App::setLocale('en');
        try {
            $fails = $validator->fails();
            $details = $validator->errors()->toArray();
        } finally {
            App::setLocale($locale);
        }

        if ($fails) {
            $error = ['error' => implode(' ', $validator->errors()->all()), 'details' => $details];

            foreach (array_keys($details) as $field) {
                if (isset($properties[$field]['enum'])) {
                    return [$args, [...$error, 'valid_options' => $properties[$field]['enum']]];
                }
            }

            return [$args, $error];
        }

        return [$args, null];
    }

    /** The schema only has strings and numbers: arrays, objects and booleans are wrong. */
    private function scalarRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
                $fail("The {$attribute} must be a string or a number.");
            }
        };
    }

    /** @return array<string, array<string, mixed>> */
    private function periodProperties(): array
    {
        return [
            'from' => ['type' => 'string', 'format' => 'date', 'description' => 'First day of the period, inclusive, YYYY-MM-DD.'],
            'to' => ['type' => 'string', 'format' => 'date', 'description' => 'Last day of the period, inclusive, YYYY-MM-DD. The period spans at most '.self::MAX_PERIOD_DAYS.' days.'],
        ];
    }

    /** @return array<string, list<mixed>> */
    private function periodRules(bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';

        return [
            'from' => [$presence, 'string', 'date_format:Y-m-d'],
            'to' => [$presence, 'string', 'date_format:Y-m-d'],
        ];
    }

    /** Order and span, once both dates are valid on their own. */
    private function validatePeriod(LaravelValidator $validator): void
    {
        $errors = $validator->errors();
        $data = $validator->getData();
        if (! isset($data['from'], $data['to']) || $errors->has('from') || $errors->has('to')) {
            return;
        }

        $from = CarbonImmutable::createFromFormat('!Y-m-d', $data['from']);
        $to = CarbonImmutable::createFromFormat('!Y-m-d', $data['to']);
        if ($to->lt($from)) {
            $errors->add('to', 'The to date must be on or after the from date.');
        } elseif ($from->diffInDays($to) + 1 > self::MAX_PERIOD_DAYS) {
            $errors->add('to', 'The period can span at most '.self::MAX_PERIOD_DAYS.' days.');
        }
    }

    /** @return array<string, mixed> */
    private function categoryProperty(string $description): array
    {
        return ['type' => 'string', 'enum' => Category::orderBy('name')->pluck('name')->all(), 'description' => $description];
    }

    /** @return list<mixed> */
    private function categoryRules(): array
    {
        return ['string', function (string $attribute, mixed $value, Closure $fail) {
            if ($this->findCategory($value) === null) {
                $fail('Unknown category. Use one of the valid options.');
            }
        }];
    }

    /** By name, ignoring case and accents: "alimentacao" is "Alimentação". */
    private function findCategory(string $name): ?Category
    {
        $wanted = Transaction::normalizeDescription($name);

        return Category::all()->first(fn (Category $category) => Transaction::normalizeDescription($category->name) === $wanted);
    }

    /** @return array<string, mixed> */
    private function directionProperty(string $description): array
    {
        return ['type' => 'string', 'enum' => self::DIRECTIONS, 'description' => $description];
    }

    /** @return list<mixed> */
    private function directionRules(): array
    {
        return ['string', 'in:'.implode(',', self::DIRECTIONS)];
    }
}

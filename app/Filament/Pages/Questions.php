<?php

namespace App\Filament\Pages;

use App\Ai\AskQuestion;
use App\Filament\Resources\Transactions\TransactionResource;
use BackedEnum;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * One question, one answer, no history. The "Fonte" block is built from the tool
 * results only; the model text is untrusted and always rendered escaped.
 */
class Questions extends Page
{
    protected string $view = 'filament.pages.questions';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?int $navigationSort = 3;

    /** Translated on display; the tool names themselves stay as the model sees them. */
    public const TOOL_LABELS = [
        'sum_by_category' => 'Sum by category',
        'list_transactions' => 'Transaction list',
        'top_counterparties' => 'Top payees/payers',
        'open_bills' => 'Open bills',
    ];

    public static function getNavigationLabel(): string
    {
        return __('Questions');
    }

    public function getTitle(): string
    {
        return __('Questions');
    }

    /** Lines per tool in the source block; the rest stays one click away in the ids. */
    private const MAX_LINES = 10;

    public ?array $data = [];

    /** @var array{text: string, has_source: bool, unverified_amounts: list<string>, sources: list<array{tool: string, label: string, arguments: string, lines: list<string>}>, links: list<array{id: int, url: string}>}|null */
    /** Set only by ask(): locked, so the browser cannot forge an answer or its source. */
    #[Locked]
    public ?array $answer = null;

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Textarea::make('question')
                    ->label(__('Question'))
                    ->placeholder(__('E.g.: How much did I spend on transport in August 2026?'))
                    ->required()
                    ->maxLength(AskQuestion::MAX_QUESTION_LENGTH)
                    ->rows(3),
            ])
            ->statePath('data');
    }

    public function ask(AskQuestion $askQuestion): void
    {
        $question = $this->form->getState()['question'];
        $this->answer = null;

        try {
            $answer = $askQuestion->ask($question);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['data.question' => $e->validator->errors()->all()]);
        } catch (Throwable $e) {
            Log::warning('Chat question failed.', ['exception' => class_basename($e)]);
            Notification::make()
                ->danger()
                ->title(__('Could not answer right now.'))
                ->body(__('The model did not answer. Check that Ollama is up and try again.'))
                ->send();

            return;
        }

        $this->answer = [
            'text' => $answer->text,
            'has_source' => $answer->hasSource(),
            'unverified_amounts' => $answer->unverifiedAmounts(),
            'sources' => array_map(fn (array $call) => [
                'tool' => $call['name'],
                'label' => isset(self::TOOL_LABELS[$call['name']]) ? __(self::TOOL_LABELS[$call['name']]) : $call['name'],
                'arguments' => collect($call['arguments'])->map(fn ($value, $key) => "$key: ".(is_scalar($value) ? $value : json_encode($value)))->implode(', '),
                'lines' => array_slice($this->lines($call['result']), 0, self::MAX_LINES),
            ], $answer->toolCalls),
            'links' => array_map(fn (int $id) => [
                'id' => $id,
                'url' => TransactionResource::getUrl('view', ['record' => $id]),
            ], $answer->transactionIds),
        ];
    }

    /**
     * The key numbers of a tool result, already formatted by the tool.
     *
     * @return list<string>
     */
    private function lines(array $result): array
    {
        if (isset($result['error'])) {
            return [__('Error: :message', ['message' => $result['error']])];
        }

        $lines = [];

        if (isset($result['category'], $result['formatted'])) {
            $lines[] = __(':name: :amount (:count transactions)', ['name' => $result['category'], 'amount' => $result['formatted'], 'count' => $result['count']]);
        }
        if (isset($result['money_in_formatted'])) {
            $lines[] = __('Money in: :in · Money out: :out', ['in' => $result['money_in_formatted'], 'out' => $result['money_out_formatted']]);
        }
        foreach ($result['categories'] ?? [] as $row) {
            $lines[] = __(':name: :amount (:count transactions)', ['name' => $row['category'], 'amount' => $row['formatted'], 'count' => $row['count']]);
        }
        foreach ($result['counterparties'] ?? [] as $row) {
            $lines[] = __(':name: :amount (:count transactions)', ['name' => $row['counterparty'], 'amount' => $row['formatted'], 'count' => $row['count']]);
        }
        if (isset($result['transactions'])) {
            $lines[] = __(':count transactions listed', ['count' => $result['count']]);
        }
        if (isset($result['bills'])) {
            $lines[] = __(':count open bills: :amount', ['count' => $result['count'], 'amount' => $result['formatted']]);
        }

        return $lines;
    }
}

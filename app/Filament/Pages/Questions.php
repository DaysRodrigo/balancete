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

    protected static ?string $navigationLabel = 'Perguntas';

    protected static ?string $title = 'Perguntas';

    protected static ?int $navigationSort = 3;

    private const TOOL_LABELS = [
        'sum_by_category' => 'Soma por categoria',
        'list_transactions' => 'Lista de transações',
        'top_counterparties' => 'Maiores favorecidos/pagadores',
        'open_bills' => 'Contas em aberto',
    ];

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
                    ->label('Pergunta')
                    ->placeholder('Ex.: Quanto gastei com transporte em agosto de 2026?')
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
                ->title('Não foi possível responder agora.')
                ->body('O modelo não respondeu. Verifique se o Ollama está no ar e tente de novo.')
                ->send();

            return;
        }

        $this->answer = [
            'text' => $answer->text,
            'has_source' => $answer->hasSource(),
            'unverified_amounts' => $answer->unverifiedAmounts(),
            'sources' => array_map(fn (array $call) => [
                'tool' => $call['name'],
                'label' => self::TOOL_LABELS[$call['name']] ?? $call['name'],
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
            return ['Erro: '.$result['error']];
        }

        $lines = [];

        if (isset($result['category'], $result['formatted'])) {
            $lines[] = "{$result['category']}: {$result['formatted']} ({$result['count']} transações)";
        }
        if (isset($result['money_in_formatted'])) {
            $lines[] = "Entradas: {$result['money_in_formatted']} · Saídas: {$result['money_out_formatted']}";
        }
        foreach ($result['categories'] ?? [] as $row) {
            $lines[] = "{$row['category']}: {$row['formatted']} ({$row['count']} transações)";
        }
        foreach ($result['counterparties'] ?? [] as $row) {
            $lines[] = "{$row['counterparty']}: {$row['formatted']} ({$row['count']} transações)";
        }
        if (isset($result['transactions'])) {
            $lines[] = "{$result['count']} transações listadas";
        }
        if (isset($result['bills'])) {
            $lines[] = "{$result['count']} contas em aberto: {$result['formatted']}";
        }

        return $lines;
    }
}

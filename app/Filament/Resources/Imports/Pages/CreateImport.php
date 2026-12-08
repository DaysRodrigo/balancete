<?php

namespace App\Filament\Resources\Imports\Pages;

use App\Actions\ImportStatement;
use App\Filament\Resources\Imports\ImportResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class CreateImport extends CreateRecord
{
    protected static string $resource = ImportResource::class;

    protected static bool $canCreateAnother = false;

    /** ImportStatement queues ParseImport: the job must never run before the import row is committed. */
    protected ?bool $hasDatabaseTransactions = false;

    protected function handleRecordCreation(array $data): Model
    {
        /** @var TemporaryUploadedFile $file */
        $file = Arr::first(Arr::wrap($data['file']));

        try {
            $account = $data['account'] === ImportResource::NEW_ACCOUNT ? $data['new_account'] : $data['account'];

            return app(ImportStatement::class)->handle($file->getRealPath(), $account, $file->getClientOriginalName());
        } catch (ValidationException $e) {
            // Same messages as the artisan command, under the form field names.
            throw ValidationException::withMessages(
                collect($e->errors())->mapWithKeys(fn (array $messages, string $field) => ["data.$field" => $messages])->all(),
            );
        } finally {
            $file->delete();
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return __('Statement received. Reading continues in the queue.');
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}

<?php

namespace App\Http\Requests\Settings;

use App\Models\ServiceConnection;
use Illuminate\Contracts\Validation\ValidationRule;

class TestServiceConnectionRequest extends ServiceConnectionRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'connection_id' => ['nullable', 'integer', 'exists:service_connections,id'],
            ...$this->typeRules(),
            ...($this->connectionType()?->isMediaServer() ? $this->mediaServerRules() : $this->storageRules()),
        ];
    }

    protected function existingConnection(): ?ServiceConnection
    {
        return ServiceConnection::query()->find($this->integer('connection_id'));
    }
}

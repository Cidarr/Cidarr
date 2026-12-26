<?php

namespace App\Enums;

use App\Models\Setting;

enum QueueOrder: string
{
    case NewImportsFirst = 'new_imports_first';
    case OldestFirst = 'oldest_first';

    private const string SETTING = 'queue_order';

    public static function current(): self
    {
        return self::tryFrom((string) Setting::read(self::SETTING)) ?? self::NewImportsFirst;
    }

    public function save(): void
    {
        Setting::write(self::SETTING, $this->value);
    }
}

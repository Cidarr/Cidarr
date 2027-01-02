<?php

use App\Models\Profile;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $this->changeCrf(from: 22, to: 24);
    }

    public function down(): void
    {
        $this->changeCrf(from: 24, to: 22);
    }

    private function changeCrf(int $from, int $to): void
    {
        $unchangedRulesHash = Profile::computeRulesHash([
            ...Profile::builtinDefinitions()[Profile::BUILTIN_MODERN_TV],
            'video_crf' => $from,
            'ten_bit' => false,
        ]);

        Profile::query()
            ->where('builtin_key', Profile::BUILTIN_MODERN_TV)
            ->where('rules_hash', $unchangedRulesHash)
            ->first()
            ?->update(['video_crf' => $to]);
    }
};

<?php

use App\Enums\HdrMode;
use App\Enums\VideoCodec;
use App\Models\Profile;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Profile::query()
            ->where('hdr_mode', HdrMode::Keep)
            ->whereNot('video_codec', VideoCodec::H264)
            ->where('smart_quality', true)
            ->get()
            ->each(fn (Profile $profile): bool => $profile->update(['smart_quality' => false]));
    }
};

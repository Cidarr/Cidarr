<?php

use App\Data\PlaybackProfile;
use App\Models\Profile;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('builtin_key')->nullable()->unique();
            $table->boolean('is_default')->default(false);
            $table->unsignedInteger('max_long_side')->nullable();
            $table->unsignedInteger('max_short_side')->nullable();
            $table->float('max_frame_rate')->nullable();
            $table->string('video_preset')->default('medium');
            $table->unsignedTinyInteger('video_crf')->default(22);
            $table->boolean('limit_max_bitrate')->default(true);
            $table->json('bitrate_ladder');
            $table->unsignedSmallInteger('stereo_bitrate')->default(160);
            $table->unsignedSmallInteger('surround_bitrate')->default(640);
            $table->string('rules_hash', 64);
            $table->timestamps();
        });

        $universal = PlaybackProfile::universal();
        $now = now();

        DB::table('profiles')->insert([
            'name' => $universal->name,
            'builtin_key' => Profile::BUILTIN_UNIVERSAL,
            'is_default' => true,
            'max_long_side' => $universal->maxLongSide,
            'max_short_side' => $universal->maxShortSide,
            'max_frame_rate' => $universal->maxFrameRate,
            'video_preset' => $universal->videoPreset,
            'video_crf' => $universal->videoCrf,
            'limit_max_bitrate' => $universal->limitMaxBitrate,
            'bitrate_ladder' => json_encode($universal->bitrateLadder, JSON_THROW_ON_ERROR),
            'stereo_bitrate' => $universal->stereoBitrate,
            'surround_bitrate' => $universal->surroundBitrate,
            'rules_hash' => Profile::computeRulesHash([
                'max_long_side' => $universal->maxLongSide,
                'max_short_side' => $universal->maxShortSide,
                'max_frame_rate' => $universal->maxFrameRate,
                'video_preset' => $universal->videoPreset,
                'video_crf' => $universal->videoCrf,
                'limit_max_bitrate' => $universal->limitMaxBitrate,
                'bitrate_ladder' => $universal->bitrateLadder,
                'stereo_bitrate' => $universal->stereoBitrate,
                'surround_bitrate' => $universal->surroundBitrate,
            ]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('profiles');
    }
};

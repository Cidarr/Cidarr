<?php

use App\Enums\HdrMode;
use App\Enums\VideoCodec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->string('video_codec')->default(VideoCodec::H264->value)->after('container');
            $table->string('hdr_mode')->default(HdrMode::Tonemap->value)->after('video_codec');
            $table->boolean('convert_dv_profile_5')->default(false)->after('hdr_mode');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn([
                'video_codec',
                'hdr_mode',
                'convert_dv_profile_5',
            ]);
        });
    }
};

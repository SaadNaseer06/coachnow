<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a coach's photo sits in its frame (Lee, Dec 2026): zoom and focus point, plus the photo's
 * own size so every page can frame it the same way.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coaches', function (Blueprint $table) {
            $table->decimal('photo_zoom', 4, 2)->nullable()->after('photo_path');
            $table->decimal('photo_focus_x', 5, 2)->nullable()->after('photo_zoom');
            $table->decimal('photo_focus_y', 5, 2)->nullable()->after('photo_focus_x');
            $table->unsignedSmallInteger('photo_width')->nullable()->after('photo_focus_y');
            $table->unsignedSmallInteger('photo_height')->nullable()->after('photo_width');
        });
    }

    public function down(): void
    {
        Schema::table('coaches', function (Blueprint $table) {
            $table->dropColumn(['photo_zoom', 'photo_focus_x', 'photo_focus_y', 'photo_width', 'photo_height']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Lee's launch list, in his order. Coordinates are town centres, used only to sort by distance. */
    private const TOWNS = [
        ['Temecula', 33.4936, -117.1484],
        ['Murrieta', 33.5539, -117.2139],
        ['Menifee', 33.7283, -117.1461],
        ['Lake Elsinore', 33.6681, -117.3273],
        ['Wildomar', 33.5989, -117.2800],
        ['Winchester', 33.7069, -117.0845],
        ['French Valley', 33.5967, -117.1083],
        ['Fallbrook', 33.3764, -117.2514],
    ];

    /**
     * Families now pick a town, not a field. A coach serves one or more towns; the exact field
     * stays on each session, as before. Existing coaches get the town their primary park is in.
     */
    public function up(): void
    {
        Schema::create('towns', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->string('slug', 80)->unique();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('coach_town', function (Blueprint $table) {
            $table->foreignId('coach_id')->constrained()->cascadeOnDelete();
            $table->foreignId('town_id')->constrained()->cascadeOnDelete();
            $table->primary(['coach_id', 'town_id']);
        });

        $now = now();
        foreach (self::TOWNS as $i => [$name, $lat, $lng]) {
            DB::table('towns')->insert([
                'name' => $name,
                'slug' => \Illuminate\Support\Str::slug($name),
                'latitude' => $lat,
                'longitude' => $lng,
                'sort_order' => $i + 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        \App\Models\Town::placeCoachesByPrimaryPark();
    }

    public function down(): void
    {
        Schema::dropIfExists('coach_town');
        Schema::dropIfExists('towns');
    }
};

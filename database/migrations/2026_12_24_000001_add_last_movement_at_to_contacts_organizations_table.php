<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts_organizations', function (Blueprint $table): void {
            // Only of archived ones: when it was archived, or the last note or person since. Empty in those
            // archived before it was kept: contacts:erase-archived-people counts them from the first night
            $table->timestamp('last_movement_at')->nullable();
            // What of its email and phone was of its people is already out, as the first of them went: with
            // fewer left, what several had would look like the last one's
            $table->boolean('details_settled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('contacts_organizations', function (Blueprint $table): void {
            $table->dropColumn(['last_movement_at', 'details_settled']);
        });
    }
};

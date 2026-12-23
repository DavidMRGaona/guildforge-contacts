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
            // Empty in those archived before it was kept: contacts:erase-archived-people counts them from
            // the first night it sees them
            $table->timestamp('archived_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contacts_organizations', function (Blueprint $table): void {
            $table->dropColumn('archived_at');
        });
    }
};

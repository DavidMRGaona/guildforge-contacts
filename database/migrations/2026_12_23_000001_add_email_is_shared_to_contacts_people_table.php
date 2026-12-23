<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts_people', function (Blueprint $table): void {
            // Several people answer it: whoever writes from it cannot be told to be this one
            $table->boolean('email_is_shared')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('contacts_people', function (Blueprint $table): void {
            $table->dropColumn('email_is_shared');
        });
    }
};

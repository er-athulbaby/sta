<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $t) {
            // The association's open "Request to edit" on a submitted entry; cleared when STA re-opens or declines.
            $t->timestamp('edit_requested_at')->nullable();
            $t->foreignId('edit_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->text('edit_request_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('submissions', function (Blueprint $t) {
            $t->dropConstrainedForeignId('edit_requested_by');
            $t->dropColumn(['edit_requested_at', 'edit_request_reason']);
        });
    }
};

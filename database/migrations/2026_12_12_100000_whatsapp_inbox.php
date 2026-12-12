<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp inbox: messages people send to Listee's number, and the text of
 * what Listee sends (so admin can read one conversation per number).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('whatsapp_inbox')) {
            Schema::create('whatsapp_inbox', function (Blueprint $table) {
                $table->id();
                $table->string('phone', 20);
                $table->string('name', 120)->nullable();
                $table->string('wamid', 128)->nullable()->unique();
                // text | image | document | audio | video | sticker | location | button | interactive | reaction | other
                $table->string('type', 20)->default('text');
                $table->text('body')->nullable();
                $table->string('media_id', 128)->nullable();
                $table->string('media_mime', 80)->nullable();
                $table->timestamp('read_at')->nullable();
                $table->timestamps();

                $table->index(['phone', 'id']);
                $table->index('read_at');
            });
        }

        if (! Schema::hasColumn('whatsapp_messages', 'body')) {
            Schema::table('whatsapp_messages', function (Blueprint $table) {
                $table->text('body')->nullable()->after('ref');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_inbox');
        if (Schema::hasColumn('whatsapp_messages', 'body')) {
            Schema::table('whatsapp_messages', function (Blueprint $table) {
                $table->dropColumn('body');
            });
        }
    }
};

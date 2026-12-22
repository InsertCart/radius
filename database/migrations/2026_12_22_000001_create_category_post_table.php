<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('category_post', function (Blueprint $table) {
            $table->foreignId('post_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->primary(['post_id', 'category_id']);
            $table->index(['category_id', 'post_id']);
        });

        // Include trashed posts so restoring one also restores its filing.
        DB::table('category_post')->insertUsing(
            ['post_id', 'category_id'],
            DB::table('posts')->select('id', 'category_id')->whereNotNull('category_id')
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('category_post');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('manager_log')) {
            return;
        }

        Schema::create('manager_log', function (Blueprint $table) {
            $table->integer('id', true);
            $table->integer('timestamp')->default(0);
            $table->integer('internalKey')->default(0);
            $table->string('username')->nullable();
            $table->integer('action')->default(0);
            $table->string('itemid', 10)->nullable()->default('0');
            $table->string('itemname')->nullable();
            $table->string('message')->default('');
            $table->string('ip', 45)->nullable();
            $table->string('useragent')->nullable();

            $table->index('internalKey');
            $table->index('action');
            $table->index('itemid');
            $table->index('itemname');
            $table->index('message');
            $table->index('timestamp');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('manager_log');
    }
};

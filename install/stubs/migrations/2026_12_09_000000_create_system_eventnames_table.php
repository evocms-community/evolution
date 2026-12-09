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
        if (Schema::hasTable('system_eventnames')) {
            return;
        }

        Schema::create('system_eventnames', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('name', 50)->default('');
            $table->integer('service')->default(0)->comment('System Service number');
            $table->string('groupname', 20)->default('');
            $table->unique('name');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('system_eventnames');
    }
};

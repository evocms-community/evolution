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
        if (Schema::hasTable('user_attributes')) {
            return;
        }

        Schema::create('user_attributes', function (Blueprint $table) {
            $table->integer('id', true);
            $table->integer('internalKey')->default(0)->index('web_user_attributes_internalkey_index');
            $table->string('fullname')->default('');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('middle_name')->nullable();
            $table->integer('role')->default(0);
            $table->string('email', 100)->default('');
            $table->string('phone', 100)->default('');
            $table->string('mobilephone', 100)->default('');
            $table->integer('blocked')->default(0);
            $table->integer('blockeduntil')->default(0);
            $table->integer('blockedafter')->default(0);
            $table->integer('logincount')->default(0);
            $table->integer('lastlogin')->default(0);
            $table->integer('thislogin')->default(0);
            $table->integer('failedlogincount')->default(0);
            $table->string('sessionid', 100)->default('');
            $table->integer('dob')->nullable()->default(0);
            $table->integer('gender')->default(0)->comment('0 - unknown, 1 - Male 2 - female');
            $table->string('country', 25)->default('');
            $table->string('street')->default('');
            $table->string('city')->default('');
            $table->string('state', 25)->default('');
            $table->string('zip', 25)->default('');
            $table->string('fax', 100)->default('');
            $table->string('photo')->default('')->comment('link to photo');
            $table->text('comment', 65535)->nullable();
            $table->integer('createdon')->default(0);
            $table->integer('editedon')->default(0);
            $table->tinyInteger('verified')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('user_attributes');
    }
};

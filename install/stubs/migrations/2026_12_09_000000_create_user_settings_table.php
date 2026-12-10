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
        if (Schema::hasTable('user_settings')) {
            return;
        }

		Schema::create('user_settings', function(Blueprint $table)
		{
			$table->integer('user')->index();
			$table->string('setting_name', 50)->default('')->index('setting_name');
			$table->text('setting_value', 65535)->nullable();
			$table->primary(['user','setting_name']);
		});
	}


	/**
	 * Reverse the migrations.
	 *
	 * @return void
	 */
	public function down()
	{
		Schema::dropIfExists('user_settings');
	}

};

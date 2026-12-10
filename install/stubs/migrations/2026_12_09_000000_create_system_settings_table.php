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
        if (Schema::hasTable('system_settings')) {
            return;
        }

		Schema::create('system_settings', function(Blueprint $table)
		{
			$table->string('setting_name', 50)->default('')->primary();
			$table->text('setting_value', 65535)->nullable();
		});
	}


	/**
	 * Reverse the migrations.
	 *
	 * @return void
	 */
	public function down()
	{
		Schema::dropIfExists('system_settings');
	}

};

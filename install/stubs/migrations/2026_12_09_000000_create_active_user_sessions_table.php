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
        if (Schema::hasTable('active_user_sessions')) {
            return;
        }

		Schema::create('active_user_sessions', function(Blueprint $table)
		{
			$table->string('sid', 32)->default('')->primary();
			$table->integer('internalKey')->default(0);
			$table->integer('lasthit')->default(0);
			$table->string('ip', 50)->default('');
		});
	}


	/**
	 * Reverse the migrations.
	 *
	 * @return void
	 */
	public function down()
	{
		Schema::dropIfExists('active_user_sessions');
	}

};

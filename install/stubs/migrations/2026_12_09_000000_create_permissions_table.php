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
        if (Schema::hasTable('permissions')) {
            return;
        }

		Schema::create('permissions', function(Blueprint $table)
		{
			$table->integer('id', true);
			$table->string('name');
			$table->string('key');
			$table->string('lang_key')->default('');
			$table->integer('group_id')->nullable();
			$table->integer('disabled')->nullable();
			$table->timestamps();
		});
	}


	/**
	 * Reverse the migrations.
	 *
	 * @return void
	 */
	public function down()
	{
		Schema::dropIfExists('permissions');
	}

};

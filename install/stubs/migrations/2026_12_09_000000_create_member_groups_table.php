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
        if (Schema::hasTable('member_groups')) {
            return;
        }

		Schema::create('member_groups', function(Blueprint $table)
		{
			$table->integer('id', true);
			$table->integer('user_group')->default(0);
			$table->integer('member')->default(0);
			$table->unique(['user_group','member'], 'ix_group_member');
		});
	}


	/**
	 * Reverse the migrations.
	 *
	 * @return void
	 */
	public function down()
	{
		Schema::dropIfExists('member_groups');
	}

};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lunar_fortis_payment_intents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('cart_id')->index();
            $table->string('transaction_api_id', 36)->unique();
            $table->string('transaction_id', 24)->nullable()->unique();
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->timestamps();
        });
    }
};

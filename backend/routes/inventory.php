<?php
use App\Http\Controllers\InventoryController;
use Illuminate\Support\Facades\Route;
Route::prefix('inventory')->controller(InventoryController::class)->group(function(){
    $modes=['issues','stock','items','categories','stores','suppliers'];
    Route::post('issues/return','returnItem');
    Route::get('{mode}/file','file')->whereIn('mode',['stock','items']);
    Route::get('{mode}/export/{format}','export')->whereIn('mode',$modes)->whereIn('format',['pdf','xlsx'])->middleware('throttle:20,1,inventory-export');
    Route::get('{mode}','index')->whereIn('mode',$modes);
    Route::match(['post','patch','delete'],'{mode}','change')->whereIn('mode',$modes);
});

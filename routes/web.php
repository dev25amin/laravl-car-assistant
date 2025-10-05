<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CarAssistantController;

Route::get('/', function () {
    return view('/');
})->middleware(['auth', 'verified'])->name('car.assistant');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // الصفحة الرئيسية للمساعد الذكي
    Route::get('/', [CarAssistantController::class, 'index'])->name('car.assistant');
    
    // === Routes الأصلية (للتوافق العكسي) ===
    // حفظ معلومات السيارة
    Route::post('/save-car-info', [CarAssistantController::class, 'saveCarInfo'])->name('car.info.save');
    // تشخيص المشاكل
    Route::post('/diagnose-problem', [CarAssistantController::class, 'diagnoseProblem'])->name('car.diagnose');
    
    // === Routes الجديدة مع الطوابير ===
    // حفظ معلومات السيارة مع الطابور
    Route::post('/save-car-info-queue', [CarAssistantController::class, 'saveCarInfoWithQueue'])->name('car.info.save.queue');
    // تشخيص المشاكل مع الطابور
    Route::post('/diagnose-problem-queue', [CarAssistantController::class, 'diagnoseProblemWithQueue'])->name('car.diagnose.queue');
    // فحص حالة المعالجة
    Route::post('/check-job-status', [CarAssistantController::class, 'checkJobStatus'])->name('job.status.check');
    // إلغاء مهمة
    Route::post('/cancel-job', [CarAssistantController::class, 'cancelJob'])->name('job.cancel');
    
    // === Routes الخدمية ===
    // معلومات Gemini
    Route::get('/gemini-info', [CarAssistantController::class, 'geminiInfo'])->name('car.gemini-info');
    // اختبار Gemini
    Route::get('/test-gemini', [CarAssistantController::class, 'testGemini'])->name('car.test-gemini');
    
    // === Routes التحليلات ===
    // عرض سجل التحليلات
    Route::get('/analysis-history', [CarAssistantController::class, 'analysisHistory'])->name('analysis.history');
    // عرض تفاصيل تحليل معين
    Route::get('/analysis/{id}', [CarAssistantController::class, 'showAnalysis'])->name('analysis.show');
    // حذف تحليل
    Route::delete('/analysis/{id}', [CarAssistantController::class, 'deleteAnalysis'])->name('analysis.delete');
    
    // === Routes التحليل السريع ===
    // التحليل السريع للصور
    Route::post('/quick-image-analysis', [CarAssistantController::class, 'quickImageAnalysis'])->name('quick.image.analysis');
    // التحليل السريع للصور مع الطابور
    Route::post('/quick-image-analysis-queue', [CarAssistantController::class, 'quickImageAnalysisWithQueue'])->name('quick.image.analysis.queue');
    
    // === Routes إدارة الطوابير (اختيارية) ===
    // عرض حالة الطوابير (للمطورين)
    Route::get('/queue-status', [CarAssistantController::class, 'queueStatus'])->name('queue.status');
    // إعادة تشغيل مهمة فاشلة
    Route::post('/retry-failed-job/{id}', [CarAssistantController::class, 'retryFailedJob'])->name('job.retry');
    // مسح الطوابير المكتملة
    Route::post('/clear-completed-jobs', [CarAssistantController::class, 'clearCompletedJobs'])->name('jobs.clear');
});

require __DIR__.'/auth.php';
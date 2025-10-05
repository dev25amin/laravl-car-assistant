<?php

namespace App\Jobs;

use App\Models\CarInfo;
use App\Models\CarAnalysis;
use App\Services\GeminiService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;

class AnalyzeCarConditionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $analysisId; // معرف السجل الموجود
    protected $carInfoData;
    private $geminiApiKey = 'AIzaSyBBr5Yc4VD7Rakv0_FHSug4r0YyVAcCx5A';
    private $geminiApiUrl = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent';

    public function __construct($analysisId, $carInfoData)
    {
        $this->analysisId = $analysisId;
        $this->carInfoData = $carInfoData;
        $this->timeout = 120; // 2 دقيقة timeout
        $this->tries = 3; // 3 محاولات
    }

    public function handle()
    {
        try {
            Log::info('بدء معالجة تحليل حالة السيارة', [
                'analysis_id' => $this->analysisId
            ]);

            // العثور على السجل الموجود
            $analysis = CarAnalysis::find($this->analysisId);
            
            if (!$analysis) {
                Log::error('لم يتم العثور على السجل', ['analysis_id' => $this->analysisId]);
                throw new \Exception('Analysis record not found');
            }

            // تحديث حالة السجل إلى "processing"
            $analysis->update(['status' => 'processing']);

            // بناء النص للتحليل
            $prompt = $this->buildCarAnalysisPrompt();

            // استدعاء Gemini API
            $analysisResult = $this->callGeminiAPI($prompt);

            // تحديث السجل الموجود بالنتيجة
            $analysis->update([
                'analysis_result' => $analysisResult,
                'status' => 'completed'
            ]);

            Log::info('تم إنجاز تحليل حالة السيارة بنجاح', [
                'analysis_id' => $this->analysisId
            ]);

        } catch (\Exception $e) {
            Log::error('خطأ في معالجة تحليل حالة السيارة', [
                'analysis_id' => $this->analysisId,
                'error' => $e->getMessage()
            ]);

            // تحديث السجل بحالة الفشل
            if (isset($analysis)) {
                $analysis->update([
                    'analysis_result' => 'فشل في التحليل: ' . $e->getMessage(),
                    'status' => 'failed'
                ]);
            }

            throw $e;
        }
    }

    private function buildCarAnalysisPrompt()
    {
        $carDetails = [];
        
        if (!empty($this->carInfoData['car_brand'])) 
            $carDetails[] = "العلامة التجارية: {$this->carInfoData['car_brand']}";
        if (!empty($this->carInfoData['car_model'])) 
            $carDetails[] = "الموديل: {$this->carInfoData['car_model']}";
        if (!empty($this->carInfoData['car_year'])) 
            $carDetails[] = "سنة الصنع: {$this->carInfoData['car_year']}";
        if (!empty($this->carInfoData['current_mileage'])) 
            $carDetails[] = "المسافة المقطوعة: {$this->carInfoData['current_mileage']} كم";
        if (!empty($this->carInfoData['last_oil_change'])) 
            $carDetails[] = "آخر تغيير زيت: {$this->carInfoData['last_oil_change']}";
        if (!empty($this->carInfoData['last_maintenance'])) 
            $carDetails[] = "آخر صيانة: {$this->carInfoData['last_maintenance']}";
        if (!empty($this->carInfoData['fuel_level'])) 
            $carDetails[] = "مستوى الوقود: {$this->carInfoData['fuel_level']}%";
        if (!empty($this->carInfoData['notes'])) 
            $carDetails[] = "ملاحظات: {$this->carInfoData['notes']}";

        $carDetailsText = !empty($carDetails) ? implode("\n", $carDetails) : "لا توجد معلومات";

        return "أنت خبير في صيانة السيارات. قم بتحليل حالة السيارة التالية وقدم نصائح للصيانة:

معلومات السيارة:
{$carDetailsText}

التاريخ الحالي: " . now()->format('Y-m-d') . "

يرجى تقديم:
1. تقييم عام لحالة السيارة
2. نصائح للصيانة الوقائية
3. التنبيهات والتحذيرات إن وجدت
4. توقيتات الصيانة القادمة المقترحة

اجعل الإجابة بالعربية وواضحة ومفيدة.";
    }

    private function callGeminiAPI($prompt)
    {
        $response = Http::timeout(30)->post($this->geminiApiUrl . '?key=' . $this->geminiApiKey, [
            'contents' => [
                [
                    'parts' => [
                        [
                            'text' => $prompt
                        ]
                    ]
                ]
            ],
            'generationConfig' => [
                'temperature' => 0.7,
                'topK' => 40,
                'topP' => 0.95,
                'maxOutputTokens' => 1024,
            ]
        ]);

        if ($response->successful()) {
            $data = $response->json();
            if (isset($data['candidates'][0]['content']['parts'][0]['text'])) {
                return $data['candidates'][0]['content']['parts'][0]['text'];
            }
        }

        throw new \Exception('فشل في الحصول على رد من Gemini API');
    }

    public function failed(\Throwable $exception)
    {
        Log::error('فشل نهائي في معالجة تحليل حالة السيارة', [
            'analysis_id' => $this->analysisId,
            'error' => $exception->getMessage()
        ]);

        // تحديث السجل بحالة الفشل النهائي
        $analysis = CarAnalysis::find($this->analysisId);
        if ($analysis) {
            $analysis->update([
                'analysis_result' => 'فشل نهائي في التحليل: ' . $exception->getMessage(),
                'status' => 'failed'
            ]);
        }
    }
}
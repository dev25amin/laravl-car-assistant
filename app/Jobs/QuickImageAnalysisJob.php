<?php

namespace App\Jobs;

use App\Models\CarAnalysis;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;

class QuickImageAnalysisJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $analysisId;
    protected $imagePath;

    public $timeout = 120;
    public $tries = 2;

    public function __construct($analysisId, $imagePath)
    {
        $this->analysisId = $analysisId;
        $this->imagePath = $imagePath;
    }

    public function handle()
    {
        try {
            Log::info("بدء تحليل الصورة السريعة: {$this->analysisId}");
            
            $analysis = CarAnalysis::find($this->analysisId);
            
            if (!$analysis) {
                Log::error("التحليل غير موجود: {$this->analysisId}");
                return;
            }

            $fullPath = storage_path('app/public/' . $this->imagePath);
            
            if (!file_exists($fullPath)) {
                throw new \Exception("الصورة غير موجودة: {$fullPath}");
            }

            $result = $this->analyzeCarImage($fullPath);

            $analysis->update([
                'analysis_result' => $result,
                'status' => 'completed'
            ]);

            Log::info("تم تحليل الصورة السريعة بنجاح: {$this->analysisId}");

        } catch (\Exception $e) {
            Log::error("خطأ في تحليل الصورة السريعة: " . $e->getMessage());
            Log::error("Stack trace: " . $e->getTraceAsString());
            
            $analysis = CarAnalysis::find($this->analysisId);
            if ($analysis) {
                $analysis->update([
                    'analysis_result' => 'فشل التحليل: ' . $e->getMessage(),
                    'status' => 'failed'
                ]);
            }
            
            throw $e;
        }
    }

    private function analyzeCarImage($imagePath)
    {
        $geminiApiKey = 'AIzaSyBBr5Yc4VD7Rakv0_FHSug4r0YyVAcCx5A';
        $geminiApiUrl = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent';

        try {
            $prompt = $this->buildQuickAnalysisPrompt();
            
            $imageData = base64_encode(file_get_contents($imagePath));
            $mimeType = mime_content_type($imagePath);

            Log::info("إرسال الصورة إلى Gemini API...");

            $response = Http::timeout(60)->post($geminiApiUrl . '?key=' . $geminiApiKey, [
                'contents' => [
                    [
                        'parts' => [
                            ['text' => $prompt],
                            [
                                'inline_data' => [
                                    'mime_type' => $mimeType,
                                    'data' => $imageData
                                ]
                            ]
                        ]
                    ]
                ],
                'generationConfig' => [
                    'temperature' => 0.3,
                    'topK' => 20,
                    'topP' => 0.8,
                    'maxOutputTokens' => 1024,
                ]
            ]);

            if ($response->successful()) {
                $data = $response->json();
                if (isset($data['candidates'][0]['content']['parts'][0]['text'])) {
                    Log::info("تم الحصول على نتيجة من Gemini API");
                    return $data['candidates'][0]['content']['parts'][0]['text'];
                }
            }

            Log::error('Gemini API Response Error: ' . $response->body());
            return 'عذراً، حدث خطأ في تحليل الصورة. يرجى المحاولة مرة أخرى.';

        } catch (\Exception $e) {
            Log::error('خطأ في تحليل صورة السيارة: ' . $e->getMessage());
            throw $e;
        }
    }

    private function buildQuickAnalysisPrompt()
    {
        return "أنت خبير في السيارات والتعرف على المركبات. قم بتحليل الصورة المرفوعة وأجب باللغة العربية فقط.

من خلال الصورة، قم بتقديم المعلومات التالية بدقة:

1. **نوع المركبة** (سيارة - شاحنة - دراجة نارية - إلخ)
2. **العلامة التجارية** (الماركة)
3. **الموديل** 
4. **سنة الصنع التقريبية**
5. **الحالة الظاهرية** من خلال الصورة:
   - الحالة الخارجية (جيدة - متوسطة - سيئة)
   - أي أضرار مرئية
   - التآكل الظاهر
6. **التقييم الميكانيكي الأولي** بناءً على المظهر الخارجي
7. **ملاحظات عامة** عن المركبة

إذا لم تتمكن من التعرف على عنصر معين، اذكر ذلك بوضوح.

اجعل إجابتك منظمة وواضحة، مع استخدام العناوين لكل قسم.";
    }

    public function failed(\Exception $exception)
    {
        Log::error("فشل Job التحليل السريع نهائياً: {$this->analysisId} - " . $exception->getMessage());
        
        $analysis = CarAnalysis::find($this->analysisId);
        if ($analysis) {
            $analysis->update([
                'analysis_result' => 'فشل التحليل بعد محاولتين',
                'status' => 'failed'
            ]);
        }
    }
}
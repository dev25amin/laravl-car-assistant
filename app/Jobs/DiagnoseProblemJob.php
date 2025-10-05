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

class DiagnoseProblemJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $analysisId; // معرف السجل الموجود
    protected $problemDescription;
    protected $carInfoData;
    protected $imagePaths;
    private $geminiApiKey = 'AIzaSyBBr5Yc4VD7Rakv0_FHSug4r0YyVAcCx5A';
    private $geminiApiUrl = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent';

    public function __construct($analysisId, $problemDescription, $carInfoData, $imagePaths = [])
    {
        $this->analysisId = $analysisId;
        $this->problemDescription = $problemDescription;
        $this->carInfoData = $carInfoData;
        $this->imagePaths = $imagePaths;
        $this->timeout = 180; // 3 دقائق timeout للتشخيص مع الصور
        $this->tries = 2;
    }

    public function handle()
    {
        try {
            Log::info('بدء معالجة تشخيص المشكلة', [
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

            // تشخيص المشكلة
            if (!empty($this->imagePaths)) {
                $diagnosis = $this->diagnoseProblemWithImages();
            } else {
                $diagnosis = $this->diagnoseProblemText();
            }

            // تحديث السجل الموجود بالنتيجة
            $analysis->update([
                'analysis_result' => $diagnosis,
                'status' => 'completed'
            ]);

            Log::info('تم إنجاز تشخيص المشكلة بنجاح', [
                'analysis_id' => $this->analysisId
            ]);

        } catch (\Exception $e) {
            Log::error('خطأ في تشخيص المشكلة', [
                'analysis_id' => $this->analysisId,
                'error' => $e->getMessage()
            ]);

            // تحديث السجل بحالة الفشل
            if (isset($analysis)) {
                $analysis->update([
                    'analysis_result' => 'فشل في التشخيص: ' . $e->getMessage(),
                    'status' => 'failed'
                ]);
            }

            throw $e;
        }
    }

    private function diagnoseProblemWithImages()
    {
        $prompt = $this->buildDiagnosisPrompt();
        
        $parts = [['text' => $prompt]];

        // إضافة الصور
        foreach ($this->imagePaths as $imagePath) {
            $fullPath = storage_path('app/public/' . $imagePath);
            
            if (file_exists($fullPath)) {
                $imageData = base64_encode(file_get_contents($fullPath));
                $mimeType = mime_content_type($fullPath);
                
                $parts[] = [
                    'inline_data' => [
                        'mime_type' => $mimeType,
                        'data' => $imageData
                    ]
                ];
            }
        }

        $parts[] = ['text' => "\n\nيرجى تحليل الصور المرفوعة وربطها بوصف المشكلة."];

        return $this->callGeminiAPI([['parts' => $parts]]);
    }

    private function diagnoseProblemText()
    {
        $prompt = $this->buildDiagnosisPrompt();
        return $this->callGeminiAPI([['parts' => [['text' => $prompt]]]]);
    }

    private function buildDiagnosisPrompt()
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

        $carDetailsText = !empty($carDetails) ? implode("\n", $carDetails) : "لا توجد معلومات";

        return "أنت خبير في تشخيص أعطال السيارات. قم بتشخيص المشكلة التالية:

وصف المشكلة:
{$this->problemDescription}

معلومات السيارة:
{$carDetailsText}

يرجى تقديم تشخيص شامل مع الحلول المقترحة.";
    }

    private function callGeminiAPI($contents)
    {
        $response = Http::timeout(45)->post($this->geminiApiUrl . '?key=' . $this->geminiApiKey, [
            'contents' => $contents,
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
        Log::error('فشل نهائي في تشخيص المشكلة', [
            'analysis_id' => $this->analysisId,
            'error' => $exception->getMessage()
        ]);

        // تحديث السجل بحالة الفشل النهائي
        $analysis = CarAnalysis::find($this->analysisId);
        if ($analysis) {
            $analysis->update([
                'analysis_result' => 'فشل نهائي في التشخيص: ' . $exception->getMessage(),
                'status' => 'failed'
            ]);
        }
    }
}
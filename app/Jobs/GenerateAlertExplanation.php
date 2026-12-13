<?php

namespace App\Jobs;

use App\Models\SurveillanceAlert;
use App\Services\AlertExplanation;
use App\Services\DemoSafety;
use App\Services\SyndromicAlertExplainer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\RateLimitedException;
use RuntimeException;
use Throwable;

class GenerateAlertExplanation implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 75;

    public bool $failOnTimeout = true;

    public function __construct(public int $alertId, public string $generationToken)
    {
        $this->onConnection('database');
        $this->onQueue('ai-explanations');
    }

    public function handle(AlertExplanation $explanations): void
    {
        if ($this->attempt()->where('ai_status', 'pending')->update(['ai_status' => 'processing']) !== 1) {
            return;
        }

        try {
            $alert = $this->attempt()->firstOrFail();
            $error = DemoSafety::explanationError($alert);
            if ($error !== null || blank(config('ai.providers.gemini.key'))) {
                $this->attempt()->update(['ai_status' => 'failed', 'ai_error' => $error ?? 'Gemini credentials are unavailable. Configure the backend API key before retrying.']);

                return;
            }
            $model = (string) config('ai.providers.gemini.models.text.default');
            if ($model === '') {
                throw new RuntimeException('Gemini model is not configured.');
            }
            $alert = $this->attempt()->firstOrFail();
            if ($alert->ai_explanation === null) {
                $this->attempt()->update(['ai_model' => $model]);
            }
            $response = SyndromicAlertExplainer::make()->prompt(
                json_encode($explanations->aggregate($alert), JSON_THROW_ON_ERROR),
                provider: 'gemini', model: $model, timeout: 25,
            );
            $data = Validator::make($response->toArray(), [
                'headline' => ['required', 'string', 'max:120'],
                'overview' => ['required', 'string', 'max:400'],

                'why_generated' => ['required', 'string', 'max:400'],
                'public_health_implications' => ['required', 'string', 'max:500'],
                'suggested_actions' => ['required', 'array', 'min:3', 'max:4'],
                'suggested_actions.*' => ['required', 'string', 'max:200', 'distinct'],
                'disclaimer' => ['required', 'string', 'max:2000'],
            ])->validate();
            $data['disclaimer'] = SyndromicAlertExplainer::DISCLAIMER;
            $data['format_version'] = 3;
            $this->attempt()->where('ai_status', 'processing')->update([
                'ai_status' => 'completed', 'ai_model' => $model, 'ai_explanation' => json_encode($data, JSON_THROW_ON_ERROR),
                'ai_generated_at' => now(), 'ai_error' => null,
            ]);
        } catch (Throwable $exception) {
            $this->failed($exception);
            $this->fail(new RuntimeException('AI explanation failed. See the saved alert generation error.'));
        }
    }

    public function failed(?Throwable $exception): void
    {
        $message = match (true) {
            $exception instanceof InvalidApiKeyException => 'Gemini authentication failed. Check the backend API key before retrying.',
            $exception instanceof RequestException && $exception->response->status() === 404 => 'The configured Gemini model is unavailable or inaccessible. Verify GEMINI_MODEL and model access; no substitute model was used.',
            $exception instanceof RateLimitedException => 'Gemini rate limit reached. Wait before retrying generation.',
            $exception instanceof ProviderConnectionException => 'Gemini connection failed or timed out. Retry when the service is available.',
            $exception instanceof ValidationException => 'Gemini returned an incomplete or invalid explanation. Retry generation.',
            default => 'AI generation or queue execution failed. Check the Gemini model, credentials, service availability and queue worker before retrying.',
        };
        $this->attempt()->whereIn('ai_status', ['pending', 'processing'])->update([
            'ai_status' => 'failed', 'ai_error' => $message,
        ]);
    }

    private function attempt(): Builder
    {
        return SurveillanceAlert::whereKey($this->alertId)->where('ai_generation_token', $this->generationToken);
    }
}

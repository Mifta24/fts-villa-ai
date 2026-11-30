<?php

namespace App\Console\Commands;

use App\Models\Villa;
use App\Services\Concierge\ConciergeService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('concierge:chat {villa? : Villa slug} {--locale=id : id|en|ja|th|zh}')]
#[Description('Talk to the AI Concierge for a villa from the terminal, for testing the tool-calling loop before the web UI exists.')]
class ConciergeChatCommand extends Command
{
    public function handle(ConciergeService $service): int
    {
        $villa = $this->argument('villa')
            ? Villa::where('slug', $this->argument('villa'))->first()
            : Villa::first();

        if (! $villa) {
            $this->error('No villa found. Seed one first: php artisan db:seed');

            return self::FAILURE;
        }

        if (blank(config('services.local_llm.base_url'))) {
            $this->error('LOCAL_LLM_BASE_URL is not set in .env — the concierge has no model endpoint to call.');

            return self::FAILURE;
        }

        $locale = $this->option('locale');
        $conversation = $service->startConversation($villa, $locale);

        $this->info("Chatting with the AI Concierge for {$villa->name} ({$locale}). Type 'exit' to quit.");
        $this->newLine();

        while (true) {
            $guestMessage = $this->ask('You');

            if ($guestMessage === null || in_array(trim($guestMessage), ['exit', 'quit'], true)) {
                break;
            }

            $message = $service->reply($villa, $conversation, $guestMessage);

            $this->newLine();
            $this->line('<fg=cyan>Concierge:</> '.($message->content ?? '(no text — see UI payload below)'));

            if ($message->ui_payload) {
                $this->line('<fg=gray>[ui_payload] '.json_encode($message->ui_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).'</>');
            }

            $conversation->refresh();
            if ($conversation->isHandedOver()) {
                $this->warn('Conversation handed over to human staff. Ending session.');
                break;
            }

            $this->newLine();
        }

        return self::SUCCESS;
    }
}

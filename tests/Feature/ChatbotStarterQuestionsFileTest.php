<?php

namespace Tests\Feature;

use Tests\TestCase;

class ChatbotStarterQuestionsFileTest extends TestCase
{
    public function test_the_starter_file_has_enough_questions_for_every_language(): void
    {
        $data = json_decode((string) file_get_contents(resource_path('ml/chatbot_starter_questions.json')), true);

        $this->assertIsArray($data);

        foreach (['en', 'tl', 'bcl'] as $code) {
            $questions = $data['questions'][$code] ?? [];
            $this->assertGreaterThanOrEqual(5, count($questions), "{$code} needs at least 5 questions");

            foreach ($questions as $question) {
                $this->assertIsString($question);
                $this->assertNotSame('', trim($question), "{$code} has an empty question");
            }

            $this->assertSame(count($questions), count(array_unique($questions)), "{$code} has duplicates");
            $this->assertNotSame('', trim((string) ($data['greeting'][$code] ?? '')), "{$code} needs a greeting");
        }
    }
}

<?php

namespace App\Http\Requests\Site;

use App\Inquiries\InquiryText;
use App\Inquiries\ReceiveInquiry;
use App\Shop\Requests\RequestText;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * What the two public request forms share (a piece from a series; a
 * commission): who is asking, the free text, and the acknowledgement that
 * Cornelia sends within the United States only. Built on the Contact
 * form's rules (SendInquiryRequest): the same name and address checks,
 * the same count of posts from one network address before anything is
 * looked at, the same respectful words.
 *
 * Free text is plain text, tidied before it is checked, and checked
 * against the refused patterns (App\Shop\Requests\RequestText, D-174).
 */
abstract class SendRequestForm extends FormRequest
{
    /** Whether the form exists at all right now; throws "not found" when it does not. */
    abstract protected function mustExist(): void;

    /** The most characters of the free text. */
    abstract protected function messageMax(): int;

    /** Whether the free text must be filled in. */
    abstract protected function messageRequired(): bool;

    public function authorize(): bool
    {
        // Before anything is checked or counted (D-154).
        $this->mustExist();

        try {
            ReceiveInquiry::countPost($this->ip());
        } catch (ValidationException $refused) {
            throw $refused->redirectTo($this->getRedirectUrl());
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');
        $email = $this->input('email');

        $this->merge([
            'name' => is_string($name) ? InquiryText::name($name) : $name,
            'email' => is_string($email) ? trim($email) : $email,
            'message' => RequestText::tidy($this->input('message')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function sharedRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.InquiryText::NAME_MAX],
            'email' => ['required', 'string', 'max:'.InquiryText::EMAIL_MAX, 'email:rfc,filter', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! InquiryText::isPlainEmailAddress($value)) {
                    $fail('That doesn’t look like an email address. It should look like name@example.com.');
                }
            }],
            'message' => [$this->messageRequired() ? 'required' : 'nullable', 'string', self::text($this->messageMax())],
            'within_us' => ['accepted'],
        ];
    }

    /** The check of a free text: its length, its web addresses, the refused patterns. */
    protected static function text(int $max): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($max): void {
            if (is_string($value) && ($problem = RequestText::problem($value, $max)) !== null) {
                $fail($problem);
            }
        };
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Please tell us your name.',
            'name.string' => 'Please tell us your name.',
            'name.max' => 'Your name can be up to :max characters.',
            'email.required' => 'Please give your email address, so Cornelia can write back.',
            'email.string' => 'Please give your email address, so Cornelia can write back.',
            'email.email' => 'That doesn’t look like an email address. It should look like name@example.com.',
            'email.max' => 'That email address is too long.',
            'message.required' => 'Please tell Cornelia what you have in mind.',
            'message.string' => 'Please tell Cornelia what you have in mind.',
            'within_us.accepted' => 'Cornelia sends within the United States only. Please tick the box to say that is all right, or write to her instead.',
        ];
    }

    /**
     * @return array{name: string, email: string, message: string|null}
     */
    public function who(): array
    {
        /** @var array{name: string, email: string, message?: string|null} $fields */
        $fields = $this->safe()->only(['name', 'email', 'message']);

        return ['name' => $fields['name'], 'email' => $fields['email'], 'message' => $fields['message'] ?? null];
    }
}

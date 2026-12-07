<?php

namespace App\Http\Requests\Site;

use App\Http\Controllers\Site\ContactController;
use App\Inquiries\InquiryText;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * What the public Contact form sends: a name, an email address and a
 * message, all plain text with firm limits. Anyone may send it; the stamp
 * and the limits on how many are for App\Inquiries\ReceiveInquiry.
 *
 * The email address must be one address in the ordinary form, checked two
 * ways (the RFC's grammar and PHP's filter): it becomes the Reply-To of the
 * email to the studio, and neither check lets through a line break, a
 * comma or a second address.
 */
class SendInquiryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');
        $email = $this->input('email');
        $message = $this->input('message');

        $this->merge([
            'name' => is_string($name) ? InquiryText::name($name) : $name,
            'email' => is_string($email) ? trim($email) : $email,
            'message' => is_string($message) ? InquiryText::message($message) : $message,
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.InquiryText::NAME_MAX],
            'email' => ['required', 'string', 'max:'.InquiryText::EMAIL_MAX, 'email:rfc,filter'],
            'message' => ['required', 'string', 'max:'.InquiryText::MESSAGE_MAX, function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && InquiryText::links($value) > InquiryText::LINKS_MAX) {
                    $fail('Please include no more than '.InquiryText::LINKS_MAX.' web addresses in your message.');
                }
            }],
        ];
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
            'email.required' => 'Please give your email address, so you can be answered.',
            'email.string' => 'Please give your email address, so you can be answered.',
            'email.email' => 'That doesn’t look like an email address. It should look like name@example.com.',
            'email.max' => 'That email address is too long.',
            'message.required' => 'Please write your message.',
            'message.string' => 'Please write your message.',
            'message.max' => 'Your message can be up to :max characters.',
        ];
    }

    /**
     * A refused form goes back to the Contact page it came from.
     */
    protected function getRedirectUrl(): string
    {
        return ContactController::address(ContactController::pieceAddress($this->input('piece')), ContactController::preview($this));
    }

    /**
     * @return array{name: string, email: string, message: string}
     */
    public function fields(): array
    {
        /** @var array{name: string, email: string, message: string} $fields */
        $fields = $this->safe()->only(['name', 'email', 'message']);

        return $fields;
    }
}

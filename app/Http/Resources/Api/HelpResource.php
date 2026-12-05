<?php

namespace App\Http\Resources\Api;

use App\Support\Help\DonorHelpContent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * The FAQ and the donation guide (`DonorHelpContent`): the same text the guest pages and the donor panel's Help page
 * show. General information; staff decide eligibility at screening. All of it is display text, so every field is a
 * plain string in the contract.
 *
 * @mixin stdClass
 */
class HelpResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(DonorHelpContent $help)
    {
        parent::__construct((object) [
            'notice' => $help->notice(),
            'categories' => $help->faqCategories(),
            'faqs' => array_map(fn (array $faq): array => [
                'id' => $faq['id'],
                'category' => $faq['category'],
                'question' => $faq['question'],
                'answer' => $faq['answer'],
            ], $help->faqs()),
            'requirements' => array_map(fn (array $item): array => [
                'title' => $item['title'],
                'description' => $item['description'],
            ], $help->requirements()),
            'steps' => array_map(fn (array $step): array => [
                'step' => $step['step'],
                'phase' => $step['phase'],
                'title' => $step['title'],
                'description' => $step['description'],
            ], $help->steps()),
        ]);
    }

    /**
     * @return array{notice: string, categories: list<string>, faqs: list<array{id: string, category: string, question: string, answer: string}>, requirements: list<array{title: string, description: string}>, steps: list<array{step: string, phase: string, title: string, description: string}>}
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var string Shown with the help: general information, staff decide eligibility at screening. */
            'notice' => $this->notice,
            /** @var list<string> The FAQ's topics, in the order they are offered. */
            'categories' => $this->categories,
            /** @var list<array{id: string, category: string, question: string, answer: string}> `category` is one of `categories`. */
            'faqs' => $this->faqs,
            /** @var list<array{title: string, description: string}> What a donor needs to be able to donate. */
            'requirements' => $this->requirements,
            /** @var list<array{step: string, phase: string, title: string, description: string}> The donation journey, in order; `phase` groups the steps. */
            'steps' => $this->steps,
        ];
    }
}

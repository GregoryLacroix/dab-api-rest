<?php

namespace App\Tests\Integration;

use App\Service\PollService;
use App\Service\SiteContent;
use App\Service\ValidationFailedException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// Vote du prochain motif : un vote par navigateur, résultats cachés avant de voter, annonce du gagnant
final class PollServiceTest extends KernelTestCase
{
    use DatabaseHelpers;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
        static::getContainer()->get(SiteContent::class)->update(['features' => ['polls' => true]]);
    }

    public function testVoteLifecycle(): void
    {
        $service = static::getContainer()->get(PollService::class);
        $poll = $service->save(null, ['title' => 'Quel sera le galet de février ?', 'endsAt' => (new \DateTimeImmutable('+7 days'))->format('Y-m-d\TH:i'), 'options' => [
            ['label' => 'Renard d’hiver', 'image' => 'https://example.test/a.jpg'],
            ['label' => 'Petit phare', 'image' => 'https://example.test/b.jpg'],
        ]]);
        [$fox, $lighthouse] = $poll->getOptions();
        $me = str_repeat('a', 32);

        $before = $service->overview($me)['poll'];
        self::assertSame('open', $before['state']);
        self::assertNull($before['options'][0]['votes'], 'résultats cachés avant de voter');

        $after = $service->vote($poll->getId(), ['option' => $fox->getId(), 'voter' => $me], '203.0.113.7', null, 'fr');
        self::assertSame($fox->getId(), $after['myVote']);
        self::assertSame(100, $after['options'][0]['percent']);
        self::assertSame($fox->getId(), $service->overview($me)['poll']['myVote'], 'ce navigateur retrouve son vote');

        try {
            $service->vote($poll->getId(), ['option' => $lighthouse->getId(), 'voter' => $me], '203.0.113.7', null, 'fr');
            self::fail('deuxième vote du même navigateur refusé');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('option', $e->violations);
        }
        for ($i = 1; $i < PollService::MAX_PER_IP; ++$i) {
            $service->vote($poll->getId(), ['option' => $lighthouse->getId(), 'voter' => str_repeat((string) $i, 32)], '203.0.113.7', null, 'fr');
        }
        try {
            $service->vote($poll->getId(), ['option' => $fox->getId(), 'voter' => str_repeat('b', 32)], '203.0.113.7', null, 'fr');
            self::fail('trop de votes depuis la même connexion');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('option', $e->violations);
        }

        $service->subscribe($poll->getId(), ['voter' => $me, 'email' => 'Marie@Example.test', 'consent' => true]);

        try {
            $service->save($poll, ['title' => 'Quel sera le galet de février ?', 'endsAt' => (new \DateTimeImmutable('+7 days'))->format('Y-m-d\TH:i'), 'options' => [
                ['id' => $fox->getId(), 'label' => 'Renard d’hiver', 'image' => 'https://example.test/a.jpg'],
                ['label' => 'Mandala glacé', 'image' => 'https://example.test/c.jpg'],
            ]]);
            self::fail('une esquisse qui a des voix ne peut pas être retirée');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('options', $e->violations);
        }

        $product = $this->product('Galet petit phare');
        try {
            $service->announce($poll, $product->getId());
            self::fail('annonce impossible avant la fin du vote');
        } catch (ValidationFailedException $e) {
            self::assertArrayHasKey('product', $e->violations);
        }
    }
}

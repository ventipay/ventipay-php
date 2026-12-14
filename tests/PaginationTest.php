<?php

declare(strict_types=1);

namespace VentiPay\Tests;

use VentiPay\Page;
use VentiPay\Types;
use VentiPay\VentiObject;
use VentiPay\VentiPayAuthError;
use VentiPay\VentiPayError;
use VentiPay\VentiPayUnknownError;

final class PaginationTest extends TestCase
{
    private const UNAUTHORIZED = ['status' => 401, 'body' => ['error' => ['type' => 'authentication_error']]];

    /**
     * @param list<string> $ids
     *
     * @return array<string, mixed>
     */
    private static function page(array $ids, bool $more, ?string $cursor = null): array
    {
        $body = ['object' => 'list', 'data' => array_map(static fn(string $id): array => ['id' => $id], $ids), 'has_more' => $more];
        if ($cursor !== null) {
            $body['next_cursor'] = $cursor;
        }

        return ['body' => $body, 'headers' => ['X-Request-Id' => 'req_1']];
    }

    /**
     * A backward page always says has_more (there is a way forward: where the
     * caller came from); has_previous and previous_cursor are its own direction.
     *
     * @param list<string> $ids
     *
     * @return array<string, mixed>
     */
    private static function backward(array $ids, bool $previous, ?string $cursor = null): array
    {
        $body = ['object' => 'list', 'data' => array_map(static fn(string $id): array => ['id' => $id], $ids), 'has_more' => true, 'has_previous' => $previous];
        if ($cursor !== null) {
            $body['previous_cursor'] = $cursor;
        }

        return ['body' => $body];
    }

    /**
     * @param iterable<VentiObject> $items
     *
     * @return list<mixed>
     */
    private static function idsOf(iterable $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            $ids[] = $item->__get('id');
        }

        return $ids;
    }

    /**
     * @param list<Sent> $sent
     *
     * @return list<string>
     */
    private static function searches(array $sent): array
    {
        return array_map(static fn(Sent $request): string => $request->search, $sent);
    }

    public function testAListGivesItsFirstPageWithTheResponseItCameIn(): void
    {
        [$venti, $script] = $this->client([self::page(['cus_1', 'cus_2'], true, 'cur_a')]);

        $first = $venti->customers->list(['limit' => 2, 'expand' => ['level']]);

        self::assertInstanceOf(Page::class, $first);
        self::assertSame(['cus_1', 'cus_2'], self::idsOf($first->data));
        self::assertContainsOnlyInstancesOf(Types\Customer::class, $first->data);
        self::assertTrue($first->hasMore);
        self::assertSame('cur_a', $first->nextCursor);
        self::assertNull($first->hasPrevious);
        self::assertNull($first->previousCursor);
        self::assertSame(200, $first->lastResponse->status);
        self::assertSame('req_1', $first->lastResponse->requestId);
        self::assertCount(1, $script->sent);
        self::assertSame('https://api.ventipay.com/v1/customers?limit=2&expand%5B%5D=level', $script->sent[0]->url);
    }

    public function testAPageIsWrittenBackAsTheApiSentItAndNothingOfTheResponseGoesWithIt(): void
    {
        $sent = '{"object":"list","data":[{"id":"cus_1","metadata":{}}],"has_more":false}';
        [$venti] = $this->client([['body' => $sent, 'headers' => ['Set-Cookie' => 'session=1']]]);

        $page = $venti->customers->list();

        self::assertSame($sent, json_encode($page));
        self::assertSame(['object' => 'list', 'data' => [['id' => 'cus_1', 'metadata' => []]], 'has_more' => false], $page->toArray());
        $page->jsonSerialize()->has_more = true;
        self::assertSame($sent, json_encode($page));
    }

    public function testAListAskedWithBothCursorsIsWalkedForwardFromTheNewOne(): void
    {
        [$venti, $script] = $this->client([self::page(['cus_2'], true), self::page(['cus_3'], false)]);

        self::assertSame(['cus_2', 'cus_3'], self::idsOf($venti->customers->list(['starting_after' => 'cus_1', 'ending_before' => 'cus_9'])));
        self::assertSame(['starting_after=cus_1&ending_before=cus_9', 'starting_after=cus_2'], self::searches($script->sent));
    }

    public function testIteratingWalksEveryPageFollowingTheCursorTheApiReturnsAndKeepingTheFilters(): void
    {
        [$venti, $script] = $this->client([
            self::page(['cus_1', 'cus_2'], true, 'cur_a'),
            self::page(['cus_3', 'cus_4'], true, 'cur_b'),
            self::page(['cus_5'], false),
        ]);

        $customers = iterator_to_array($venti->customers->list(['limit' => 2, 'country' => 'cl']));

        self::assertSame(['cus_1', 'cus_2', 'cus_3', 'cus_4', 'cus_5'], self::idsOf($customers));
        // Each item has its own place in the walk, so collecting them by key loses none.
        self::assertSame([0, 1, 2, 3, 4], array_keys($customers));
        self::assertSame(
            ['limit=2&country=cl', 'limit=2&country=cl&starting_after=cur_a', 'limit=2&country=cl&starting_after=cur_b'],
            self::searches($script->sent),
        );
    }

    public function testAListStartedWithEndingBeforeIsWalkedBackwardAwayFromTheCursor(): void
    {
        [$venti, $script] = $this->client([
            self::backward(['cus_48', 'cus_49'], true, 'cur_48'),
            self::backward(['cus_46', 'cus_47'], true),
            self::backward(['cus_45'], false),
        ]);

        $customers = $venti->customers->list(['limit' => 2, 'ending_before' => 'cus_50'])->toList(limit: 100);

        self::assertSame(['cus_49', 'cus_48', 'cus_47', 'cus_46', 'cus_45'], self::idsOf($customers));
        self::assertSame(
            ['limit=2&ending_before=cus_50', 'limit=2&ending_before=cur_48', 'limit=2&ending_before=cus_46'],
            self::searches($script->sent),
        );
    }

    public function testWithoutACursorTheNextPageStartsAfterTheLastId(): void
    {
        [$venti, $script] = $this->client([self::page(['cus_1', 'cus_2'], true), self::page(['cus_3'], false)]);

        self::assertCount(3, iterator_to_array($venti->customers->list()));
        self::assertSame('starting_after=cus_2', $script->sent[1]->search);
    }

    public function testToListStopsAtItsLimitAndAsksForNoPageItDoesNotNeed(): void
    {
        [$venti, $script] = $this->client([self::page(['cus_1', 'cus_2'], true, 'cur_a'), self::page(['cus_3', 'cus_4'], true, 'cur_b')]);

        $customers = $venti->customers->list(['limit' => 2])->toList(limit: 3);

        self::assertSame(['cus_1', 'cus_2', 'cus_3'], self::idsOf($customers));
        self::assertCount(2, $script->sent);

        // The page already holds what is asked for: nothing else is fetched.
        [$venti, $script] = $this->client([self::page(['cus_1', 'cus_2'], true, 'cur_a')]);
        self::assertSame(['cus_1', 'cus_2'], self::idsOf($venti->customers->list()->toList(limit: 2)));
        self::assertCount(1, $script->sent);
    }

    public function testToListAsksForPagesAsLargeAsItsLimitAllowsWhenTheListHasNoPageSizeOfItsOwn(): void
    {
        // The first page is already there when toList is called: the ones after it are the large ones.
        [$venti, $script] = $this->client([self::page(['cus_1', 'cus_2'], true, 'cur_a'), self::page(['cus_3'], false)]);
        $venti->customers->list(['country' => 'cl'])->toList(limit: 1000);
        self::assertSame(['country=cl', 'country=cl&starting_after=cur_a&limit=200'], self::searches($script->sent));

        [$venti, $small] = $this->client([self::page(['cus_1'], true, 'cur_a'), self::page(['cus_2'], false)]);
        $venti->customers->list()->toList(limit: 50);
        self::assertSame(['', 'starting_after=cur_a&limit=50'], self::searches($small->sent));

        [$venti, $own] = $this->client([self::page(['cus_1'], true, 'cur_a'), self::page(['cus_2'], false)]);
        $venti->customers->list(['limit' => 5])->toList(limit: 1000);
        self::assertSame(['limit=5', 'limit=5&starting_after=cur_a'], self::searches($own->sent));
    }

    public function testToListRefusesToRunWithoutALimit(): void
    {
        [$venti] = $this->client([self::page(['cus_1'], false), self::page(['cus_1'], false)]);

        $this->caught(VentiPayError::class, static fn() => $venti->customers->list()->toList(limit: -1), 'needs a limit');
        /** @phpstan-ignore arguments.count */
        $this->caught(\ArgumentCountError::class, static fn() => $venti->customers->list()->toList());
    }

    public function testALimitOf0TakesNothing(): void
    {
        [$venti, $script] = $this->client([self::page(['cus_1'], true)]);

        self::assertSame([], $venti->customers->list()->toList(limit: 0));
        self::assertCount(1, $script->sent);
    }

    public function testAPageThatClaimsMoreButIsEmptyEndsTheWalkInsteadOfLooping(): void
    {
        [$venti, $script] = $this->client([self::page([], true)]);

        self::assertSame([], $venti->customers->list()->toList(limit: 10));
        self::assertCount(1, $script->sent);
    }

    public function testAPageThatClaimsMoreAndCannotSayFromWhereEndsTheWalkToo(): void
    {
        [$venti, $script] = $this->client([['body' => ['data' => [['name' => 'no id']], 'has_more' => true]]]);

        self::assertCount(1, iterator_to_array($venti->customers->list()));
        self::assertCount(1, $script->sent);
    }

    public function testAPageIsIteratedFromItselfOnEveryTimeItIsIterated(): void
    {
        [$venti, $script] = $this->client([
            self::page(['cus_1', 'cus_2'], true, 'cur_a'),
            self::page(['cus_3'], false),
            self::page(['cus_3'], false),
        ]);

        $first = $venti->customers->list(['limit' => 2]);

        self::assertSame(['cus_1', 'cus_2', 'cus_3'], self::idsOf($first));
        self::assertSame(['cus_1'], self::idsOf($first->toList(limit: 1)));
        self::assertCount(2, $script->sent);
        // A second walk asks for the following pages again: the first is the only one kept.
        self::assertSame(['cus_1', 'cus_2', 'cus_3'], self::idsOf($first));
        self::assertCount(3, $script->sent);
    }

    public function testAFailedListFailsWhereItIsAskedFor(): void
    {
        [$venti] = $this->client([self::UNAUTHORIZED]);
        $this->caught(VentiPayAuthError::class, static fn() => $venti->customers->list());

        // The second page fails where the walk reaches it, with the first already given.
        [$venti, $script] = $this->client([self::page(['cus_1'], true, 'cur_a'), self::UNAUTHORIZED]);
        $seen = [];
        $this->caught(VentiPayAuthError::class, static function () use ($venti, &$seen): void {
            foreach ($venti->customers->list() as $customer) {
                $seen[] = $customer->id;
            }
        });
        self::assertSame(['cus_1'], $seen);
        self::assertCount(2, $script->sent);
    }

    public function testAnAnswerThatIsNotAListIsAnErrorNotAnEmptyPage(): void
    {
        [$venti] = $this->client([
            ['body' => ['id' => 'cus_1'], 'headers' => ['X-Request-Id' => 'req_5']],
            ['body' => [['id' => 'cus_1']]],
            ['body' => ['data' => ['a' => ['id' => 'cus_1']]]],
        ]);

        $caught = $this->caught(VentiPayUnknownError::class, static fn() => $venti->customers->list(), 'answered 200 with a body that is not a page of a list');
        self::assertSame('req_5', $caught->requestId);
        $this->caught(VentiPayUnknownError::class, static fn() => $venti->customers->list(), 'with a body that is not a page of a list');
        $this->caught(VentiPayUnknownError::class, static fn() => $venti->customers->list(), 'with a body that is not a page of a list');
    }

    public function testTheOptionsOfAListGoWithEveryOneOfItsPages(): void
    {
        [$venti, $script] = $this->client([self::page(['cus_1'], true, 'cur_a'), self::page(['cus_2'], false)]);

        iterator_to_array($venti->customers->list(options: ['headers' => ['X-Trace' => 'abc']]));

        self::assertSame(['abc', 'abc'], array_map(static fn(Sent $request): string => $request->headers['x-trace'], $script->sent));
    }

    public function testAListUnderAnObjectKeepsItsIdOnEveryPage(): void
    {
        [$venti, $script] = $this->client([self::page(['pm_1'], true, 'cur_a'), self::page(['pm_2'], false)]);

        iterator_to_array($venti->customers->listPaymentMethods('cus_1'));

        self::assertSame(['/v1/customers/cus_1/payment_methods', '/v1/customers/cus_1/payment_methods'], array_map(static fn(Sent $request): string => $request->path, $script->sent));
    }
}

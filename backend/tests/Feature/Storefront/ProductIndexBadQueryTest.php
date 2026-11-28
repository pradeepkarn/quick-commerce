<?php

/*
| Scanners send filters in shapes the page never makes (lists inside lists, lists where text goes). The product list
| must ignore them instead of failing.
*/

dataset('bad filters', [
    'nested brands' => [['brands' => [['x' => 'y']]]],
    'nested countries' => [['countries' => [['IN']]]],
    'nested attrs' => [['attrs' => ['color' => [['red']]]]],
    'attrs as text' => [['attrs' => 'red']],
    'brands as text' => [['brands' => 'lego']],
    'list for words' => [['q' => ['robot']]],
    'list for category' => [['category' => ['toys']]],
    'list for vertical' => [['vertical' => ['dolls']]],
    'list for price' => [['min_price' => ['1'], 'max_price' => ['2']]],
    'list for discount' => [['min_discount' => ['10']]],
    'list for sort' => [['sort' => ['newest']]],
    'list for in stock' => [['in_stock' => ['1']]],
]);

test('the product list ignores filters in shapes it never makes', function (array $query) {
    $this->get(route('products.index', $query))->assertOk();
})->with('bad filters');

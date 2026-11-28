<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\PartnerCompany;
use App\Models\Product;
use Tests\TestCase;

class StockControlTest extends TestCase
{
    private PartnerCompany $company;
    private Product $burger;
    private Product $soda;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->createCompany();
        $category = Category::create(['partner_company_id' => $this->company->id, 'name' => 'Lanches']);
        $this->burger = Product::create(['category_id' => $category->id, 'name' => 'Burger', 'price' => 20, 'quantity' => 5]);
        $this->soda = Product::create(['category_id' => $category->id, 'name' => 'Refri', 'price' => 6, 'quantity' => 2]);

        $this->actingAsApi($this->createUser($this->company, 'USER', ['vendas']));
    }

    private function openOrder(): int
    {
        return $this->postJson('/api/orders', [])->assertCreated()->json('order.id');
    }

    private function addItem(int $orderId, Product $product, int $quantity)
    {
        return $this->postJson("/api/order-items/order/{$orderId}/item", [
            'product_id' => $product->id,
            'quantity'   => $quantity,
        ]);
    }

    public function test_closing_an_order_deducts_stock(): void
    {
        $order = $this->openOrder();
        $this->addItem($order, $this->burger, 3)->assertCreated();
        $this->addItem($order, $this->soda, 2)->assertCreated();

        // Itens em comanda aberta ainda não baixam o estoque
        $this->assertSame(5, $this->burger->fresh()->quantity);

        $this->postJson("/api/orders/{$order}/close", ['payment_method' => 'pix'])->assertOk();

        $this->assertSame(2, $this->burger->fresh()->quantity);
        $this->assertSame(0, $this->soda->fresh()->quantity);
    }

    public function test_cannot_add_more_than_available_stock(): void
    {
        $order = $this->openOrder();

        $this->addItem($order, $this->soda, 3)
            ->assertStatus(422)
            ->assertJsonPath('stock.0.available', 2);

        $item = $this->addItem($order, $this->soda, 2)->assertCreated()->json('item.id');

        // Aumentar a quantidade além do estoque também é bloqueado; diminuir, não
        $this->putJson("/api/order-items/{$item}", ['quantity' => 3])->assertStatus(422);
        $this->putJson("/api/order-items/{$item}", ['quantity' => 1])->assertOk();

        // Outra linha do mesmo produto conta junto com a já lançada
        $this->addItem($order, $this->soda, 2)->assertStatus(422);
        $this->addItem($order, $this->soda, 1)->assertCreated();
    }

    public function test_closing_is_blocked_when_stock_ran_out_meanwhile(): void
    {
        $order = $this->openOrder();
        $this->addItem($order, $this->burger, 4)->assertCreated();

        // Outra venda consumiu o estoque enquanto a comanda estava aberta
        $outra = $this->openOrder();
        $this->addItem($outra, $this->burger, 3)->assertCreated();
        $this->postJson("/api/orders/{$outra}/close", ['payment_method' => 'dinheiro'])->assertOk();

        $this->postJson("/api/orders/{$order}/close", ['payment_method' => 'pix'])
            ->assertStatus(422)
            ->assertJsonPath('stock.0.product', 'Burger')
            ->assertJsonPath('stock.0.requested', 4)
            ->assertJsonPath('stock.0.available', 2);

        // Nada mudou: a comanda segue aberta e o estoque não ficou negativo
        $this->assertSame('aberto', Order::find($order)->status);
        $this->assertSame(2, $this->burger->fresh()->quantity);
    }

    public function test_unpaid_order_deducts_once_and_paying_later_does_not_deduct_again(): void
    {
        $order = $this->openOrder();
        $this->addItem($order, $this->burger, 2)->assertCreated();

        $this->postJson("/api/orders/{$order}/close", ['payment_method' => 'pendente'])->assertOk();
        $this->assertSame(3, $this->burger->fresh()->quantity);

        $this->postJson("/api/orders/{$order}/close", ['payment_method' => 'dinheiro'])->assertOk();
        $this->assertSame(3, $this->burger->fresh()->quantity);
    }

    public function test_cancelling_restores_only_what_was_deducted(): void
    {
        // Comanda aberta cancelada: nada a devolver
        $aberta = $this->openOrder();
        $this->addItem($aberta, $this->burger, 2)->assertCreated();
        $this->deleteJson("/api/orders/{$aberta}")->assertOk();
        $this->assertSame(5, $this->burger->fresh()->quantity);

        // Comanda finalizada cancelada: devolve o estoque
        $fechada = $this->openOrder();
        $this->addItem($fechada, $this->burger, 2)->assertCreated();
        $this->postJson("/api/orders/{$fechada}/close", ['payment_method' => 'pix'])->assertOk();
        $this->assertSame(3, $this->burger->fresh()->quantity);

        $this->deleteJson("/api/orders/{$fechada}")->assertOk();
        $this->assertSame(5, $this->burger->fresh()->quantity);

        // Comanda fechada antes do controle de estoque (sem marca) não devolve nada
        $antiga = $this->openOrder();
        $this->addItem($antiga, $this->burger, 1)->assertCreated();
        Order::whereKey($antiga)->update(['status' => 'fechado', 'closed_at' => now()]);
        $this->deleteJson("/api/orders/{$antiga}")->assertOk();
        $this->assertSame(5, $this->burger->fresh()->quantity);
    }
}

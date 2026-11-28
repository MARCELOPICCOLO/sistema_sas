<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;

/**
 * Controle de estoque das vendas.
 *
 * O estoque é baixado quando a comanda é finalizada (paga ou "não paga") e
 * devolvido se uma comanda já baixada for cancelada. A venda é bloqueada
 * quando não há estoque suficiente — o estoque nunca fica negativo.
 */
class OrderStock
{
    /**
     * Verifica se cabe mais uma quantidade do produto na comanda aberta,
     * somando o que já está lançado nela (exceto o item que está sendo alterado).
     */
    public static function checkItem(Order $order, Product $product, int $quantity, ?int $ignoreItemId = null): ?JsonResponse
    {
        $jaNaComanda = (int) $order->items()
            ->where('product_id', $product->id)
            ->when($ignoreItemId, fn ($q) => $q->where('id', '!=', $ignoreItemId))
            ->sum('quantity');

        $necessario = $jaNaComanda + $quantity;

        if ($necessario <= (int) $product->quantity) {
            return null;
        }

        $disponivel = max(0, (int) $product->quantity - $jaNaComanda);

        return self::insufficient([[
            'product_id' => $product->id,
            'product'    => $product->name,
            'requested'  => $necessario,
            'available'  => (int) $product->quantity,
        ]], $disponivel > 0
            ? "Estoque insuficiente para \"{$product->name}\": só há mais {$disponivel} disponível(is)."
            : "Estoque insuficiente para \"{$product->name}\": não há unidades disponíveis.");
    }

    /**
     * Baixa o estoque dos itens da comanda. Deve rodar dentro de uma transação.
     * Retorna a resposta de erro (e não baixa nada) se faltar estoque.
     */
    public static function deduct(Order $order): ?JsonResponse
    {
        $porProduto = $order->items()
            ->selectRaw('product_id, SUM(quantity) as quantity')
            ->groupBy('product_id')
            ->pluck('quantity', 'product_id');

        if ($porProduto->isEmpty()) {
            return null;
        }

        // Trava os produtos para duas vendas simultâneas não usarem o mesmo estoque.
        $produtos = Product::whereIn('id', $porProduto->keys())->lockForUpdate()->get()->keyBy('id');

        $faltas = [];
        foreach ($porProduto as $productId => $quantidade) {
            $produto = $produtos->get($productId);

            if ($produto && (int) $quantidade > (int) $produto->quantity) {
                $faltas[] = [
                    'product_id' => $produto->id,
                    'product'    => $produto->name,
                    'requested'  => (int) $quantidade,
                    'available'  => (int) $produto->quantity,
                ];
            }
        }

        if ($faltas) {
            $lista = implode('; ', array_map(
                fn ($f) => "{$f['product']} (no pedido: {$f['requested']}, em estoque: {$f['available']})",
                $faltas,
            ));

            return self::insufficient($faltas, "Estoque insuficiente para finalizar: {$lista}.");
        }

        foreach ($porProduto as $productId => $quantidade) {
            if ($produto = $produtos->get($productId)) {
                $produto->decrement('quantity', (int) $quantidade);
            }
        }

        $order->forceFill(['stock_deducted_at' => now()])->save();

        return null;
    }

    /**
     * Devolve ao estoque o que a comanda baixou. Deve rodar dentro de uma transação.
     */
    public static function restore(Order $order): void
    {
        if (!$order->stock_deducted_at) {
            return;
        }

        $porProduto = $order->items()
            ->selectRaw('product_id, SUM(quantity) as quantity')
            ->groupBy('product_id')
            ->pluck('quantity', 'product_id');

        $produtos = Product::whereIn('id', $porProduto->keys())->lockForUpdate()->get()->keyBy('id');

        foreach ($porProduto as $productId => $quantidade) {
            $produtos->get($productId)?->increment('quantity', (int) $quantidade);
        }

        $order->forceFill(['stock_deducted_at' => null])->save();
    }

    private static function insufficient(array $faltas, string $mensagem): JsonResponse
    {
        return response()->json([
            'message' => $mensagem,
            'errors'  => ['stock' => [$mensagem]],
            'stock'   => $faltas,
        ], 422);
    }
}

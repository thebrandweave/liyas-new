
<?php
// Fetch products only for their IDs and images
$products_stmt = $pdo->query("
    SELECT product_id, image
    FROM products
    WHERE status = 'active'
");
$db_products = $products_stmt->fetchAll(PDO::FETCH_ASSOC);

// Hardcoded products and prices
$fixed_products = [
    [
        'name' => '2 Litre',
        'price' => 150.00,
        'litre' => '2',
        'image_name' => '2 Litre'
    ],
    [
        'name' => '1 Litre',
        'price' => 120.00,
        'litre' => '1',
        'image_name' => '1 Litre'
    ],
    [
        'name' => '500ml',
        'price' => 140.00,
        'litre' => '0.5',
        'image_name' => '500ml'
    ],
    [
        'name' => '250ML',
        'price' => 120.00,
        'litre' => '0.25',
        'image_name' => '250ML'
    ]
];

// Match database images with hardcoded products.
// Update image filenames here if your database uses different names.
$products = [];

foreach ($fixed_products as $fixed) {
    $matched_product = null;

    foreach ($db_products as $db_product) {
        $image = strtolower($db_product['image']);

        if (strpos($image, strtolower($fixed['image_name'])) !== false) {
            $matched_product = $db_product;
            break;
        }
    }

    $products[] = [
        'product_id' => $matched_product['product_id'] ?? null,
        'name' => $fixed['name'],
        'price' => $fixed['price'],
        'image' => $matched_product['image'] ?? '',
        'litre' => $fixed['litre']
    ];
}
?>

<style>
.products-list {
    padding: 4rem 0;
    width: 100%;
}

.product-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 24px;
    max-width: 1400px;
    margin: auto;
}

.product-card {
    background: #fff;
    border-radius: 20px;
    padding: 1.5rem;
    text-align: center;
    box-shadow: 0 10px 30px rgba(15,23,42,0.06);
    transition: .3s ease;
    width: 100%;
    box-sizing: border-box;
}

.product-card:hover {
    transform: translateY(-4px);
    box-shadow: 0 15px 35px rgba(59,142,191,.15);
}

.product-image-wrap {
    height: 180px;
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 1rem;
}

.product-image-wrap img {
    height: 160px;
    width: auto;
    max-width: 100%;
    object-fit: contain;
}

.product-info h4 {
    font-size: 1rem;
    margin: .5rem 0;
    color: #0f172a;
    font-weight: 700;
}

.by {
    font-size: .8rem;
    color: #64748b;
}

.by span {
    font-weight: 600;
}

.price-section {
    margin: 1.5rem 0 1rem;
}

.new-price {
    font-weight: 700;
    color: #0b2e4e;
    font-size: 1.15rem;
    margin: 0;
}

.add-btn {
    background: #3b8ebf;
    color: #fff;
    border: none;
    padding: 11px 28px;
    border-radius: 30px;
    cursor: pointer;
    font-weight: 600;
    transition: all .25s ease;
    min-height: 44px;
    width: 100%;
}

.add-btn:hover {
    background: #3bb6c4;
    transform: translateY(-2px);
}

.prod-page {
    text-decoration: none;
    display: block;
}

@media(max-width: 992px) {
    .product-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media(max-width: 575px) {
    .products-list {
        padding: 2rem 0;
    }

    .product-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 12px;
        padding: 0 10px;
    }

    .product-card {
        padding: 1rem .75rem;
    }

    .product-image-wrap {
        height: 130px;
    }

    .product-image-wrap img {
        height: 115px;
    }

    .new-price {
        font-size: .95rem;
    }
}
</style>

<section class="products-list">
    <div class="container">

        <div class="product-grid">

            <?php foreach ($products as $product): ?>

                <div class="product-card">

                    <div class="product-image-wrap">
                        <?php if (!empty($product['image'])): ?>
                            <img
                                src="<?= BASE_URL ?>/admin/uploads/products/<?= htmlspecialchars($product['image']) ?>"
                                alt="<?= htmlspecialchars($product['name']) ?>"
                            >
                        <?php endif; ?>
                    </div>

                    <div class="product-info">

                        <h4>
                            <?= htmlspecialchars($product['name']) ?>
                        </h4>

                        <p class="by">By <span>Liyas</span></p>

                        <div class="price-section">
                            <p class="new-price">
                                ₹<?= number_format($product['price'], 2) ?>/Case
                            </p>
                        </div>

                        <?php if (isset($_SESSION['user_id']) && $product['product_id']): ?>

                            <button
                                type="button"
                                class="add-btn"
                                onclick="addLiyasProduct(
                                    '<?= htmlspecialchars($product['product_id'], ENT_QUOTES) ?>',
                                    '<?= htmlspecialchars($product['name'], ENT_QUOTES) ?>',
                                    <?= $product['price'] ?>,
                                    '<?= htmlspecialchars(BASE_URL . '/admin/uploads/products/' . $product['image'], ENT_QUOTES) ?>'
                                )"
                            >
                                Add
                            </button>

                        <?php else: ?>

                            <button
                                type="button"
                                class="add-btn"
                                onclick="window.location.href='<?= BASE_URL ?>/login/'"
                            >
                                Add
                            </button>

                        <?php endif; ?>

                    </div>
                </div>

            <?php endforeach; ?>

        </div>
    </div>
</section>

<script>
function addLiyasProduct(id, name, price, image) {

    if (window.LiyasCart) {

        window.LiyasCart.add({
            id: String(id),
            name: name,
            price: Number(price),
            image: image
        });

        window.LiyasCart.toggle(true);

    } else {
        console.error("LiyasCart is not loaded.");
    }

}
</script>

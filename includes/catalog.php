<?php
declare(strict_types=1);

/** One query for products, all options and option attributes; no per-product SQL. */
function catalog_payload(PDO $pdo): array
{
    $rows = $pdo->query("SELECT p.id,p.slug,p.name,p.description,CAST(p.price AS CHAR) price,
        p.category,p.image_path,p.available,p.stock_qty,p.created_at,
        v.id variant_id,CAST(v.price AS CHAR) variant_price,v.stock_qty variant_stock,
        v.is_available variant_available,v.label variant_label,attrs.attributes,
        cats.category_id catalog_category_id,cats.category_name catalog_category_name
        FROM products p
        LEFT JOIN product_variants v ON v.product_id=p.id
        LEFT JOIN (
            SELECT m.variant_id,GROUP_CONCAT(CONCAT(a.name,'=',av.value)
                ORDER BY a.sort_order,a.name SEPARATOR '; ') attributes
            FROM product_variant_attribute_values m
            JOIN product_attribute_values av ON av.id=m.attribute_value_id
            JOIN product_attributes a ON a.id=av.attribute_id
            GROUP BY m.variant_id
        ) attrs ON attrs.variant_id=v.id
        LEFT JOIN (
            SELECT MIN(id) category_id,
                MIN(COALESCE(NULLIF(TRIM(category),''),'Uncategorized')) category_name
            FROM products WHERE available=1
            GROUP BY COALESCE(NULLIF(TRIM(category),''),'Uncategorized')
        ) cats ON cats.category_name=COALESCE(NULLIF(TRIM(p.category),''),'Uncategorized')
        WHERE p.available=1 ORDER BY p.id,v.id");
    $products=[];
    $categories=[];
    foreach ($rows as $row) {
        $id=(int)$row['id'];
        if (!isset($products[$id])) {
            $product=array_intersect_key($row,array_flip([
                'id','slug','name','description','price','category','image_path',
                'available','stock_qty','created_at'
            ]));
            $product['has_variants']=0;
            $product['variants']=[];
            $products[$id]=$product;
            // SQL grouping uses the same database collation as DISTINCT categories.
            $categories[(int)$row['catalog_category_id']]=$row['catalog_category_name'];
        }
        if ($row['variant_id']!==null) {
            // Hidden options still establish that choosing an option is mandatory.
            $products[$id]['has_variants']=1;
            if ((int)$row['variant_available']===1) {
                $products[$id]['variants'][]=[
                    'id'=>$row['variant_id'],'price'=>$row['variant_price'],
                    'stock_qty'=>$row['variant_stock'],'is_available'=>$row['variant_available'],
                    'label'=>$row['variant_label'],'attributes'=>$row['attributes'],
                ];
            }
        }
    }
    $categories=array_values($categories);
    natcasesort($categories);
    return ['products'=>array_values($products),'categories'=>array_values($categories)];
}

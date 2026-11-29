# Product Recycle Bin — Manual QA Checklist

1. **Move to Recycle Bin (Single & Bulk)**
   - Go to **Admin → Products**.
   - Click the trash icon on a product row; verify the confirmation says *"Move \"...\" to Recycle Bin? You can restore it later from Recycle Bin."*
   - Confirm and verify the flash message shows `"1 product moved to Recycle Bin."` with a **View Recycle Bin** link, and the sidebar **Recycle Bin** badge increments.
   - Select multiple products and choose **Bulk Actions → Move to Recycle Bin**; verify all move to the bin.

2. **Storefront & Search Exclusion**
   - Visit the homepage, `/shop`, `/category/{slug}`, `/product/{slug}` (must return 404), `/sitemap.xml`, and search autocomplete for the trashed product.
   - Verify it does not appear anywhere, and if it was in an active shopping cart, reloading `/cart` removes it with an availability notice.

3. **Duplicate Slug / SKU Protection**
   - In **Admin → Products → Add product**, enter the SKU or slug of a trashed product; verify the error states it is used by a product in the Recycle Bin.
   - In **Admin → Import CSV**, upload a CSV row matching a trashed product SKU; verify it flags a Recycle Bin conflict and does not silently update the trashed product.

4. **One-Click Restore & Category Edge Case**
   - Go to **Admin → Recycle Bin**, click **Restore** on a trashed product.
   - Verify it restores immediately without a confirmation page, returns to its previous status (`Active` / `Draft` / `Inactive`), and shows a flash with an **Edit product** link.
   - Trash a product, deactivate or delete its category, then restore the product; verify it restores with `category_id = NULL` and notifies the admin.

5. **Permanent Purge & Retention**
   - Use **Delete permanently** (single, bulk, and **Empty Bin**); verify the product and its uploaded images are removed.
   - Test saving **Auto-Purge Retention** (`0` = never, `30` = 30 days).
   - Run `php cron/purge_recycle_bin.php --dry-run --verbose` via CLI to verify retention scanning.

6. **RBAC Permissions**
   - Log in as a **Manager**: verify they can view the Recycle Bin and restore products, while permanent purge and retention controls are hidden/blocked (`403`).
   - Log in as an **Editor**: verify the Recycle Bin page is inaccessible (`403`).

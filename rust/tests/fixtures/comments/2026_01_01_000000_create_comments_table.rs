use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema().create("comments", |table| { table.id(); }).await
}

pub async fn down(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema().drop("comments").await
}

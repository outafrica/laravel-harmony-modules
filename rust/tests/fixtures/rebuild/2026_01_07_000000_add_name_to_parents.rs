use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.query("ALTER TABLE parents ADD COLUMN name TEXT").statement().await?;
    Ok(())
}

// Rebuilds the table, as SQLite needs for many changes.
pub async fn down(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.query("CREATE TABLE rebuilt (id INTEGER PRIMARY KEY)").statement().await?;
    tx.query("INSERT INTO rebuilt SELECT id FROM parents").statement().await?;
    tx.query("DROP TABLE parents").statement().await?;
    tx.query("ALTER TABLE rebuilt RENAME TO parents").statement().await?;
    Ok(())
}

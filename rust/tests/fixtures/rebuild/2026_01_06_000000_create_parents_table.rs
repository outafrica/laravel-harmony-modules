use laravel::db::{Connection, Transaction};

pub async fn migrate(db: &Connection) -> laravel::Result<()> {
    db.query("CREATE TABLE parents (id INTEGER PRIMARY KEY)").statement().await?;
    db.query("CREATE TABLE children (parent_id INTEGER REFERENCES parents (id) ON DELETE CASCADE)").statement().await?;
    Ok(())
}

pub async fn down(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.query("DROP TABLE children").statement().await?;
    tx.query("DROP TABLE parents").statement().await?;
    Ok(())
}

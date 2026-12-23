
#[laravel::input]
#[validate(anyone)]
pub struct Upload {
    #[validate(required)]
    title: String,
    #[validate(required)]
    file: laravel::http::UploadedFile,
}

pub async fn upload(form: laravel::prelude::Valid<Upload>) -> laravel::Result<String> {
    let bytes = form.file.bytes().await?;
    let sum: u64 = bytes.iter().map(|byte| u64::from(*byte)).sum();
    Ok(format!("{}|{}|{}|{sum}", form.title, form.file.client_name(), bytes.len()))
}

/// The tags of the module's script, from the app's Vite build.
pub async fn assets() -> laravel::view::Html {
    laravel::view::vite(["Modules/Payments/resources/assets/js/app.js"])
}

//! The `migrations!` macro. Use it through `laravel-harmony-modules`, which documents it.

mod migrations;

use proc_macro::TokenStream;

#[proc_macro]
pub fn migrations(input: TokenStream) -> TokenStream {
    syn::parse(input)
        .and_then(migrations::expand)
        .unwrap_or_else(syn::Error::into_compile_error)
        .into()
}

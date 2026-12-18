// Pas de console supplémentaire sous Windows en production.
#![cfg_attr(not(debug_assertions), windows_subsystem = "windows")]

fn main() {
    conventionist_lib::run()
}

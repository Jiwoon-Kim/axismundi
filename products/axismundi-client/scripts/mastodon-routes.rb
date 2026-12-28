# Prints the Mastodon API route and scope catalogue as JSON. Run inside a Mastodon web container:
#   docker exec -i <web container> bin/rails runner - < scripts/mastodon-routes.rb
# Used by scripts/mastodon-routes.ps1, which writes or checks core/data/mastodon-routes.json.
require "json"

PREFIXES = %w[/api/ /oauth/ /.well-known/ /nodeinfo].freeze

routes = Rails.application.routes.routes.filter_map do |route|
  path = route.path.spec.to_s.delete_suffix("(.:format)")
  next unless PREFIXES.any? { |prefix| path.start_with?(prefix) }
  next if route.verb.blank?
  action = [route.defaults[:controller], route.defaults[:action]].compact.join("#")
  { "method" => route.verb, "path" => path, "action" => action }
end.uniq.sort_by { |route| [route["path"], route["method"]] }

# Every scope the server knows (Doorkeeper default + optional scopes, in its order), with its English
# description as the authorization page shows it (empty where Mastodon has none in English).
scopes = Doorkeeper.configuration.scopes.to_a.map do |scope|
  { "name" => scope, "description" => I18n.t("doorkeeper.scopes.#{scope}", locale: :en, default: "") }
end

puts JSON.pretty_generate({ "software" => "mastodon", "version" => Mastodon::Version.to_s, "routes" => routes, "scopes" => scopes })

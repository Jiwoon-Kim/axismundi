# Prints the Mastodon API route catalogue as JSON. Run inside a Mastodon web container:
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

puts JSON.pretty_generate({ "software" => "mastodon", "version" => Mastodon::Version.to_s, "routes" => routes })

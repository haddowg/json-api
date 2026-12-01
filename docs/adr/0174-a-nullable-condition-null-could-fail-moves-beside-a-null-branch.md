# A nullable condition null could fail moves beside a null branch

A `oneOf` whose members carry no type matches `null` in each of them, and a `not` or `const` can
refuse it outright, so a null branch beside them left documents refusing a `null` the server
accepts. Such a condition moves into an `anyOf` with the null type, as the compiled validation
schema does, and joins the combined constraints tier, which already names that wrapper. A `oneOf`
whose members each refuse `null`, and a lone `anyOf`, keep their appended branch, so documents that
were already right do not move.

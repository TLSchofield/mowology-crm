require 'xcodeproj'
proj = Xcodeproj::Project.new('IttaiWalk.xcodeproj')
target = proj.new_target(:ui_test_bundle, 'IttaiWalk', :ios, '17.0')
g = proj.main_group.new_group('Walk', 'Walk')
ref = g.new_file('WalkTests.swift')
target.add_file_references([ref])
target.build_configurations.each do |c|
  c.build_settings['PRODUCT_BUNDLE_IDENTIFIER'] = 'ca.mowology.ittaiwalk'
  c.build_settings['DEVELOPMENT_TEAM'] = 'FFJBDJKQ9H'
  c.build_settings['CODE_SIGN_STYLE'] = 'Automatic'
  c.build_settings['SWIFT_VERSION'] = '5.9'
  c.build_settings['GENERATE_INFOPLIST_FILE'] = 'YES'
  c.build_settings['TARGETED_DEVICE_FAMILY'] = '1'
end
scheme = Xcodeproj::XCScheme.new
scheme.add_test_target(target)
scheme.save_as('IttaiWalk.xcodeproj', 'IttaiWalk', true)
proj.save
puts 'ok'
